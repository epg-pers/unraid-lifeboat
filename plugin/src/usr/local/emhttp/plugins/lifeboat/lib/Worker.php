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
        if (!in_array($command, ['backup', 'restore'], true)) {
            fwrite(STDERR, "Usage: lifeboat-worker backup|restore|watchdog [--trigger manual|schedule] [--request FILE]\n");
            return self::EXIT_FAILED;
        }

        Files::ensureDir($this->app->paths->stateDir);
        $lock = fopen($this->app->paths->lockFile(), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return self::EXIT_BUSY;
        }
        @unlink($this->app->paths->cancelFile());
        $id = JobState::newId($command);
        $state = new JobState($this->app->paths, $command, $id);
        try {
            $run = $command === 'backup'
                ? $this->backup($state, $id, $options['trigger'] ?? 'manual')
                : $this->restore($state, $id, (string) ($options['request'] ?? ''));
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
            flock($lock, LOCK_UN);
            fclose($lock);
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
        $job = new BackupJob($this->app->paths, $this->app->destinations, $this->app->containers, $state, fn (): bool => $this->app->cancelled());
        $run = $job->run($config, $id, $trigger);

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
        if ($trigger === 'schedule' && in_array($run['status'], ['success', 'warning'], true) && !$this->app->cancelled()) {
            $run['maintenance'] = $this->app->maintenance->runDue($config, $state, time());
        }
        return $run;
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
        $manifest = Manifest::parse($restic->dump((string) $request['manifestSnapshot'], '/' . Manifest::FILENAME));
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
