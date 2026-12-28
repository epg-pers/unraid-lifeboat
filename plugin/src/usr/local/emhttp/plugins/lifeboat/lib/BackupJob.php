<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ContainerHost;
use Throwable;

/**
 * Runs one backup: every enabled item to every enabled destination, then the
 * manifest and the retention policy. One item failing never stops the others,
 * and a container stopped for its backup is always started again.
 */
final class BackupJob
{
    /** @var (callable():bool) */
    private $cancelled;
    private readonly Journal $journal;

    /**
     * @param callable():bool $cancelled
     */
    public function __construct(
        private readonly Paths $paths,
        private readonly Destinations $destinations,
        private readonly ContainerHost $containers,
        private readonly JobState $state,
        callable $cancelled,
    ) {
        $this->cancelled = $cancelled;
        $this->journal = new Journal($paths);
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed> the run record for the history
     */
    public function run(array $config, string $runId, string $trigger): array
    {
        $run = [
            'id' => $runId,
            'type' => 'backup',
            'trigger' => $trigger,
            'started' => time(),
            'finished' => null,
            'status' => 'success',
            'message' => '',
            'items' => [],
            'destinations' => [],
            'bytesAdded' => 0,
        ];

        $clients = [];
        foreach ($config['destinations'] as $dest) {
            if (empty($dest['enabled'])) {
                continue;
            }
            $id = (string) $dest['id'];
            $run['destinations'][$id] = ['name' => $dest['name'], 'status' => 'success', 'message' => '', 'manifest' => ''];
            try {
                $client = $this->destinations->restic($dest, (string) $config['password'], (int) $config['limits']['uploadKbps']);
                $client->unlock();
                if (!$client->exists()) {
                    $this->state->log("Preparing {$dest['name']} for its first backup");
                    $client->init();
                }
                $clients[$id] = $client;
            } catch (Throwable $e) {
                $run['destinations'][$id]['status'] = 'failed';
                $run['destinations'][$id]['message'] = $e->getMessage();
                $this->state->log("{$dest['name']}: {$e->getMessage()}");
            }
        }
        if ($clients === []) {
            return $this->finish($run, 'failed', 'No destination could be reached.');
        }

        $live = $this->liveContainers();
        $todo = $this->plan($config, $live);
        $manifestItems = [];
        $index = 0;
        foreach ($todo as $item) {
            if (($this->cancelled)()) {
                break;
            }
            $index++;
            $this->state->step("Backing up {$item['name']}", $index, count($todo));
            $record = $this->backupItem($item, $config, $clients, $runId);
            $run['items'][] = $record;
            $run['bytesAdded'] += $record['bytesAdded'];
            if ($record['status'] !== 'failed') {
                // The manifest lists what was really saved, so a restore never touches anything else.
                $manifestItems[] = array_merge($item['manifest'], ['paths' => $record['paths'], 'excludes' => $item['excludes'],
                    'partial' => !empty($record['partial']), 'snapshots' => $record['snapshots']]);
            }
        }

        if (($this->cancelled)()) {
            $stuck = array_column(array_filter($run['items'], static fn (array $i): bool => !empty($i['restartFailed'])), 'name');
            return $this->finish($run, 'cancelled', $stuck === []
                ? 'Cancelled. Containers that were stopped have been started again.'
                : 'Cancelled. These containers could not be started again: ' . implode(', ', $stuck) . '.');
        }

        $this->state->step('Saving the backup index');
        $manifest = Manifest::build($runId, $this->paths->version(), $manifestItems, $this->safeNetworks(), $this->autostart());
        foreach ($clients as $id => $client) {
            try {
                $forDest = $manifest;
                foreach ($forDest['items'] as &$mi) {
                    $mi['snapshot'] = $mi['snapshots'][$id] ?? '';
                    unset($mi['snapshots']);
                }
                unset($mi);
                $forDest['items'] = array_values(array_filter($forDest['items'], static fn (array $i): bool => $i['snapshot'] !== ''));
                $json = json_encode($forDest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $saved = $client->backupDocument($runId, Manifest::ITEM_ID, Manifest::FILENAME, $json);
                $run['destinations'][$id]['manifest'] = $saved['snapshot'];
            } catch (Throwable $e) {
                $run['destinations'][$id]['status'] = 'failed';
                $run['destinations'][$id]['message'] = 'Could not save the backup index: ' . $e->getMessage();
                $this->state->log($run['destinations'][$id]['message']);
            }
        }

        // Retention works on whole runs. If something failed today, the older runs may hold
        // its only good copy, so nothing is removed until a run completes in full.
        $allSaved = array_filter($run['items'], static fn (array $i): bool => $i['status'] === 'failed') === [] && count($run['items']) === count($todo);
        if (!$allSaved) {
            $this->state->log('Old backups were kept because not everything could be backed up this time.');
            return $this->finish($run, ...$this->verdict($run, count($todo)));
        }
        $this->state->step('Removing old backups');
        foreach ($clients as $id => $client) {
            if ($run['destinations'][$id]['manifest'] === '' || count(array_filter($run['items'], static fn (array $i): bool => !isset($i['snapshots'][$id]))) > 0) {
                // Nothing is removed from a destination that is misbehaving.
                continue;
            }
            try {
                $client->forget($config['retention']);
            } catch (Throwable $e) {
                $this->state->log("Could not remove old backups from {$run['destinations'][$id]['name']}: {$e->getMessage()}");
                if ($run['destinations'][$id]['status'] === 'success') {
                    $run['destinations'][$id]['status'] = 'warning';
                    $run['destinations'][$id]['message'] = 'Old backups could not be removed: ' . $e->getMessage();
                }
            }
        }

        return $this->finish($run, ...$this->verdict($run, count($todo)));
    }

    /**
     * @param array<string,mixed>                $config
     * @param array<string,array<string,mixed>>|null $live containers by name, or null when Docker cannot be read
     * @return list<array<string,mixed>>
     */
    private function plan(array $config, ?array $live): array
    {
        $todo = [];
        foreach ($config['items'] as $itemId => $item) {
            if (empty($item['enabled'])) {
                continue;
            }
            $itemId = (string) $itemId;
            if ($itemId === 'flash') {
                $todo[] = ['id' => 'flash', 'name' => 'Unraid settings', 'paths' => [$this->paths->flashConfig], 'excludes' => $item['excludes'],
                    'container' => null, 'mode' => 'live',
                    'manifest' => ['id' => 'flash', 'type' => 'flash', 'name' => 'Unraid settings', 'paths' => [$this->paths->flashConfig]]];
            } elseif ($itemId === 'vms') {
                $todo[] = ['id' => 'vms', 'name' => 'Virtual machine definitions', 'paths' => [$this->paths->libvirtDir], 'excludes' => $item['excludes'],
                    'container' => null, 'mode' => 'live',
                    'manifest' => ['id' => 'vms', 'type' => 'vms', 'name' => 'Virtual machine definitions', 'paths' => [$this->paths->libvirtDir]]];
            } else {
                $name = substr($itemId, strlen('container:'));
                $c = $live[$name] ?? null;
                $template = $this->paths->templatesDir . '/my-' . $name . '.xml';
                $todo[] = ['id' => $itemId, 'name' => $name, 'paths' => $item['paths'], 'excludes' => $item['excludes'],
                    'container' => $c === null ? null : $name, 'missing' => $c === null, 'mode' => $item['mode'], 'dockerDown' => $live === null,
                    'manifest' => [
                        'id' => $itemId, 'type' => 'container', 'name' => $name, 'paths' => $item['paths'],
                        'container' => [
                            'image' => $c['image'] ?? '',
                            'running' => $c['running'] ?? false,
                            'network' => $c['network'] ?? '',
                            'ip' => $c['ip'] ?? '',
                            'templateXml' => is_file($template) ? (string) file_get_contents($template) : '',
                        ],
                    ]];
            }
        }
        return $todo;
    }

    /**
     * @param array<string,mixed>  $item
     * @param array<string,mixed>  $config
     * @param array<string,Restic> $clients
     * @return array<string,mixed>
     */
    private function backupItem(array $item, array $config, array $clients, string $runId): array
    {
        $record = ['id' => $item['id'], 'name' => $item['name'], 'status' => 'success', 'message' => '', 'snapshots' => [],
            'bytesAdded' => 0, 'bytesTotal' => 0, 'files' => 0, 'paths' => []];
        if (!empty($item['dockerDown'])) {
            // Without Docker there is no telling whether the container is running, so its data is not copied.
            $record['status'] = 'failed';
            $record['message'] = 'Docker could not be read, so this container was not backed up.';
            $this->state->log("{$item['name']}: {$record['message']}");
            return $record;
        }
        $paths = array_values(array_filter($item['paths'], static fn (string $p): bool => file_exists($p)));
        $record['paths'] = $paths;
        if ($paths === []) {
            $record['status'] = 'failed';
            $record['message'] = $item['paths'] === [] ? 'No folders are selected for this item.' : 'None of its folders exist any more.';
            $this->state->log("{$item['name']}: {$record['message']}");
            return $record;
        }
        $notes = [];
        if (count($paths) < count($item['paths'])) {
            $notes[] = 'Some folders no longer exist and were skipped.';
        }
        if (!empty($item['missing'])) {
            $notes[] = 'The container no longer exists; its folders were backed up as they are.';
        }

        $stopped = false;
        try {
            if ($item['container'] !== null && $item['mode'] === 'stop' && $this->isRunning($item['container'])) {
                $this->state->log("Stopping {$item['name']}");
                $this->journal->stopped($item['container']);
                $stopped = true;
                $this->containers->stop($item['container'], (int) $config['limits']['stopTimeout']);
            }
            foreach ($clients as $destId => $client) {
                if (($this->cancelled)()) {
                    break;
                }
                try {
                    $result = $client->backup($runId, $item['id'], $paths, $item['excludes'], fn (array $p) => $this->state->progress($p));
                    $record['snapshots'][$destId] = $result['snapshot'];
                    $record['bytesAdded'] += $result['bytesAdded'];
                    $record['bytesTotal'] = max($record['bytesTotal'], $result['bytesTotal']);
                    $record['files'] = max($record['files'], $result['files']);
                    if ($result['partial']) {
                        $record['partial'] = true;
                        $notes[] = 'Some files could not be read: ' . implode('; ', array_slice($result['errors'], 0, 3));
                    }
                } catch (Throwable $e) {
                    $notes[] = $e->getMessage();
                    $this->state->log("{$item['name']}: {$e->getMessage()}");
                }
            }
        } catch (Throwable $e) {
            $notes[] = $e->getMessage();
            $this->state->log("{$item['name']}: {$e->getMessage()}");
        } finally {
            if ($stopped) {
                try {
                    $this->state->log("Starting {$item['name']}");
                    $this->containers->start((string) $item['container']);
                    $this->journal->started((string) $item['container']);
                } catch (Throwable $e) {
                    $notes[] = 'IMPORTANT: the container could not be started again: ' . $e->getMessage();
                    $this->state->log("{$item['name']}: could not be started again: {$e->getMessage()}");
                    $record['restartFailed'] = true;
                }
            }
        }

        if ($record['snapshots'] === []) {
            $record['status'] = 'failed';
        } elseif ($notes !== [] || count($record['snapshots']) < count($clients)) {
            $record['status'] = 'warning';
        }
        $record['message'] = implode(' ', array_unique($notes));
        return $record;
    }

    /**
     * @param array<string,mixed> $run
     * @return array{0:string,1:string}
     */
    private function verdict(array $run, int $planned): array
    {
        $failed = count(array_filter($run['items'], static fn (array $i): bool => $i['status'] === 'failed'));
        $warned = count(array_filter($run['items'], static fn (array $i): bool => $i['status'] === 'warning'));
        $destProblems = count(array_filter($run['destinations'], static fn (array $d): bool => $d['status'] !== 'success'));
        if ($planned === 0) {
            return ['failed', 'Nothing is selected to back up.'];
        }
        if ($failed === $planned) {
            return ['failed', 'Nothing could be backed up.'];
        }
        if (array_filter($run['destinations'], static fn (array $d): bool => ($d['manifest'] ?? '') !== '') === []) {
            return ['failed', 'The backup index could not be saved, so this backup cannot be restored from.'];
        }
        if ($failed > 0 || $warned > 0 || $destProblems > 0) {
            $parts = [];
            if ($failed > 0) {
                $parts[] = "$failed failed";
            }
            if ($warned > 0) {
                $parts[] = "$warned finished with warnings";
            }
            if ($destProblems > 0) {
                $parts[] = "$destProblems destination" . ($destProblems === 1 ? '' : 's') . ' had problems';
            }
            return ['warning', 'Backup finished, but ' . implode(', ', $parts) . '.'];
        }
        return ['success', 'Backup finished: ' . $planned . ' item' . ($planned === 1 ? '' : 's') . ' saved.'];
    }

    /**
     * @param array<string,mixed> $run
     * @return array<string,mixed>
     */
    private function finish(array $run, string $status, string $message): array
    {
        $run['status'] = $status;
        $run['message'] = $message;
        $run['finished'] = time();
        return $run;
    }

    /**
     * @return array<string,array<string,mixed>>|null null when Docker cannot be read
     */
    private function liveContainers(): ?array
    {
        try {
            $byName = [];
            foreach ($this->containers->containers() as $c) {
                $byName[$c['name']] = $c;
            }
            return $byName;
        } catch (Throwable $e) {
            $this->state->log('Docker could not be read: ' . $e->getMessage());
            return null;
        }
    }

    private function isRunning(string $name): bool
    {
        foreach ($this->containers->containers() as $c) {
            if ($c['name'] === $name) {
                return $c['running'];
            }
        }
        return false;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function safeNetworks(): array
    {
        try {
            return $this->containers->networks();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<string> container names in Unraid's start order
     */
    private function autostart(): array
    {
        $names = [];
        foreach (@file($this->paths->autostartFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $names[] = (string) strtok($line, ' ');
        }
        return $names;
    }
}
