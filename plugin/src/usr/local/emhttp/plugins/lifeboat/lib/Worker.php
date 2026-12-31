<?php

declare(strict_types=1);

namespace Lifeboat;

use Throwable;

/**
 * Entry point for background work. Only one job runs at a time.
 */
final class Worker
{
    public const EXIT_OK = 0;
    public const EXIT_FAILED = 1;
    public const EXIT_BUSY = 75;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * @param list<string> $argv arguments after the script name
     */
    public function main(array $argv): int
    {
        $command = $argv[0] ?? '';
        $options = self::options(array_slice($argv, 1));
        if ($command === 'watchdog') {
            $this->app->maintenance->watchdog($this->app->config->load(), time());
            return self::EXIT_OK;
        }
        if ($command === 'schedule') {
            // Run when the plugin is installed: removing it deletes the schedule, and the saved settings still ask for one.
            if ($this->app->config->exists() && !$this->app->config->unreadable()) {
                $this->app->schedule->apply($this->app->config->load());
            }
            return self::EXIT_OK;
        }
        if ($command === 'measure') {
            // Started by the web page to size the folders it is showing; needs no job lock.
            $this->app->folderSizes->measureWaiting();
            return self::EXIT_OK;
        }
        if (!in_array($command, ['backup', 'restore', 'recover', 'purge'], true)) {
            fwrite(STDERR, "Usage: lifeboat-worker backup|restore|recover|purge|watchdog|schedule|measure [--trigger manual|schedule] [--request FILE]\n");
            return self::EXIT_FAILED;
        }

        Files::ensureDir($this->app->paths->stateDir);
        if ($command === 'recover' && (new Journal($this->app->paths))->isEmpty()) {
            return self::EXIT_OK; // nothing to do, so never compete with a backup for the lock
        }
        $lock = fopen($this->app->paths->lockFile(), 'c');
        $locked = $lock !== false && flock($lock, LOCK_EX | LOCK_NB);
        // A scheduled backup waits out a recovery pass rather than skipping the night.
        for ($i = 0; !$locked && $lock !== false && $command === 'backup' && ($options['trigger'] ?? '') === 'schedule' && $i < 120; $i++) {
            sleep(1);
            $locked = flock($lock, LOCK_EX | LOCK_NB);
        }
        if ($lock === false || !$locked) {
            if ($command === 'restore' && isset($options['request'])) {
                @unlink($options['request']); // it holds the storage keys and the password
            }
            return self::EXIT_BUSY;
        }
        if ($command === 'recover') {
            $this->recover();
            flock($lock, LOCK_UN);
            fclose($lock);
            return self::EXIT_OK;
        }
        if (($options['trigger'] ?? '') === 'schedule') {
            // A job started from the web UI clears this itself, so that an early Cancel is not lost.
            @unlink($this->app->paths->cancelFile());
        }
        $this->cancelOnSignal();
        $id = JobState::newId($command);
        $state = new JobState($this->app->paths, $command, $id);
        // Holding the lock means no job is running, so anything in the journal was left by one that died.
        $this->recover();
        try {
            $run = match ($command) {
                'backup' => $this->backup($state, $id, $options['trigger'] ?? 'manual'),
                'purge' => (new PurgeJob($this->app->destinations, $this->app->history, $state, fn (): bool => $this->app->cancelled(), $this->app->paths->mountRoot))
                    ->run($this->app->config->load(), $id, (string) ($options['item'] ?? ''), (string) ($options['folder'] ?? '')),
                default => $this->restore($state, $id, (string) ($options['request'] ?? '')),
            };
            $this->app->history->add($run);
            $state->finish((string) $run['status'], (string) $run['message']);
            return in_array($run['status'], ['success', 'warning'], true) ? self::EXIT_OK : self::EXIT_FAILED;
        } catch (Throwable $e) {
            $state->finish('failed', $e->getMessage());
            $this->app->history->add(['id' => $id, 'type' => $command, 'trigger' => $options['trigger'] ?? 'manual', 'started' => time(),
                'finished' => time(), 'status' => 'failed', 'message' => $e->getMessage(), 'items' => []]);
            if ($command === 'backup') {
                $this->app->notifier->notify('alert', 'Backup failed', $e->getMessage());
            }
            return self::EXIT_FAILED;
        } finally {
            @unlink($this->app->paths->cancelFile());
            // The stored size of each destination has changed.
            array_map('unlink', glob($this->app->paths->stateDir . '/stats-*.json') ?: []);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function recover(): void
    {
        $journal = new Journal($this->app->paths);
        if ($journal->isEmpty()) {
            return;
        }
        $report = $journal->recover($this->app->containers, $this->app->vms);
        try {
            $snapshots = new VmSnapshots($this->app->vms, $journal, static function (string $line): void {
            });
            $report = array_merge($report, $snapshots->recover());
        } catch (Throwable) {
            // The VM service is not answering. The entry stays in the journal and the next pass tries again.
        }
        if ($report !== []) {
            $this->app->notifier->notify('warning', 'Lifeboat cleaned up after an interrupted job', implode(' ', $report));
        }
    }

    /**
     * Treats a polite kill (shutdown, array stop) as Cancel, so containers are started again on the way out.
     */
    private function cancelOnSignal(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        $cancel = fn () => @touch($this->app->paths->cancelFile());
        foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
            pcntl_signal($signal, $cancel);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function backup(JobState $state, string $id, string $trigger): array
    {
        $config = $this->app->config->load();
        if (empty($config['setupComplete'])) {
            throw new \RuntimeException('Lifeboat has not been set up yet.');
        }
        $job = new BackupJob($this->app->paths, $this->app->destinations, $this->app->containers, $state, fn (): bool => $this->app->cancelled(), $this->app->vms, null, $this->app->notes);
        $run = $job->run($config, $id, $trigger);

        $unmerged = array_filter($run['items'], static fn (array $i): bool => !empty($i['snapshotStuck']));
        if ($unmerged !== []) {
            $this->app->notifier->notify('alert', 'A virtual machine snapshot was not merged', implode(', ', array_column($unmerged, 'name'))
                . ' still run on a temporary snapshot file. They keep working; do not delete the file. Lifeboat keeps trying to merge it.');
        }

        $restartFailed = array_filter($run['items'], static fn (array $i): bool => !empty($i['restartFailed']));
        if ($restartFailed !== []) {
            $this->app->notifier->notify('alert', 'Containers were left stopped', implode(', ', array_column($restartFailed, 'name')) . ' could not be started again after the backup.');
        }
        if ($run['status'] === 'failed' && !empty($config['notify']['onFailure'])) {
            $this->app->notifier->notify('alert', 'Backup failed', (string) $run['message']);
        } elseif ($run['status'] === 'warning' && !empty($config['notify']['onFailure'])) {
            $this->app->notifier->notify('warning', 'Backup finished with problems', (string) $run['message']);
        } elseif ($run['status'] === 'success' && !empty($config['notify']['onSuccess'])) {
            $this->app->notifier->notify('normal', 'Backup finished', (string) $run['message']);
        }
        if (in_array($run['status'], ['success', 'warning'], true) && !$this->app->cancelled()) {
            $this->recordUsage($config, $run, $state);
        }
        if ($trigger === 'schedule' && in_array($run['status'], ['success', 'warning'], true) && !$this->app->cancelled()) {
            $run['maintenance'] = $this->app->maintenance->runDue($config, $state, time());
        }
        return $run;
    }

    /** Seconds to wait for one destination's size: the job is not finished until this is. */
    private const MEASURE_TIMEOUT = 120;

    /**
     * Notes how much each destination holds now, while the backup engine's index is still at hand.
     * It is only for the storage chart, so a failure here is logged and nothing more.
     *
     * @param array<string,mixed> $config
     * @param array<string,mixed> $run
     */
    private function recordUsage(array $config, array $run, JobState $state): void
    {
        $bytes = [];
        $state->step('Measuring storage');
        foreach ($config['destinations'] as $destination) {
            $id = (string) $destination['id'];
            if (($run['destinations'][$id]['manifest'] ?? '') === '') {
                continue;
            }
            try {
                $bytes[$id] = $this->app->destinations->restic($destination, (string) $config['password'])->stats(self::MEASURE_TIMEOUT)['bytes'];
            } catch (Throwable $e) {
                $state->log("The size of {$destination['name']} could not be measured: {$e->getMessage()}");
            }
        }
        try {
            $this->app->usage->record(time(), $bytes);
        } catch (Throwable $e) {
            $state->log("The storage figures could not be saved: {$e->getMessage()}");
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function restore(JobState $state, string $id, string $requestFile): array
    {
        $request = Files::readJson($requestFile);
        @unlink($requestFile);
        if ($request === null) {
            throw new \RuntimeException('The restore request could not be read.');
        }
        $state->step('Reading the backup index');
        $restic = $this->app->destinations->restic((array) $request['destination'], (string) $request['password']);
        $restic->unlock();
        $manifest = Manifest::parse($restic->dump((string) $request['manifestSnapshot'], '/' . Manifest::FILENAME), $this->app->paths->mountRoot);
        $job = new RestoreJob($this->app->paths, $this->app->containers, $this->app->vms, $state, fn (): bool => $this->app->cancelled());
        $run = $job->run($restic, $manifest, $request, $id);
        if (!empty($request['adoptConfig']) && $this->app->config->exists()) {
            $this->app->schedule->apply($this->app->config->load());
        }
        return $run;
    }

    /**
     * @param list<string> $args
     * @return array<string,string>
     */
    private static function options(array $args): array
    {
        $options = [];
        for ($i = 0; $i < count($args); $i++) {
            if (str_starts_with($args[$i], '--') && isset($args[$i + 1])) {
                $options[substr($args[$i], 2)] = $args[++$i];
            }
        }
        return $options;
    }
}
