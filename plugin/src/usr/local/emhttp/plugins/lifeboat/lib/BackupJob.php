<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ContainerHost;
use Lifeboat\System\VmHost;
use Throwable;

/**
 * Runs one backup: every enabled item to every enabled destination, then the
 * manifest and the retention policy. One item failing never stops the others,
 * a container stopped for its backup is always started again, and a virtual
 * machine's temporary snapshot is always merged back.
 */
final class BackupJob
{
    /** @var (callable():bool) */
    private $cancelled;
    private readonly Journal $journal;
    private readonly ?VmSnapshots $snapshots;
    /** @var callable(list<string>):bool */
    private $resolves;

    /**
     * @param callable():bool             $cancelled
     * @param (callable(list<string>):bool)|null $resolves whether every one of these host names can be looked up; replaced in tests
     */
    /** The name an image is stored under. */
    public const IMAGE_FILE = 'image.tar';

    public function __construct(
        private readonly Paths $paths,
        private readonly Destinations $destinations,
        private readonly ContainerHost $containers,
        private readonly JobState $state,
        callable $cancelled,
        ?VmHost $vms = null,
        ?callable $resolves = null,
        private readonly ?RestoreNotes $notes = null,
    ) {
        $this->resolves = $resolves ?? static function (array $hosts): bool {
            foreach ($hosts as $host) {
                if (filter_var($host, FILTER_VALIDATE_IP) === false && @gethostbynamel($host) === false) {
                    return false;
                }
            }
            return true;
        };
        $this->cancelled = $cancelled;
        $this->journal = new Journal($paths);
        $this->snapshots = $vms === null ? null : new VmSnapshots($vms, $this->journal, fn (string $line) => $this->state->log($line));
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
            // Kept out of the history: a machine's definition can hold a console password.
            $extra = $record['manifest'] ?? [];
            unset($record['manifest']);
            $run['items'][] = $record;
            $run['bytesAdded'] += $record['bytesAdded'];
            if ($record['status'] !== 'failed') {
                // The manifest lists what was really saved, so a restore never touches anything else.
                $manifestItems[] = array_merge($item['manifest'], $extra, ['paths' => $record['paths'], 'excludes' => $item['excludes'],
                    'partial' => !empty($record['partial']), 'snapshots' => $record['snapshots'], 'imageSnapshots' => $record['imageSnapshots'] ?? []]);
            }
        }

        if (($this->cancelled)()) {
            $stuck = array_column(array_filter($run['items'], static fn (array $i): bool => !empty($i['restartFailed'])), 'name');
            $unmerged = array_column(array_filter($run['items'], static fn (array $i): bool => !empty($i['snapshotStuck'])), 'name');
            $message = $stuck === []
                ? 'Cancelled. Containers that were stopped have been started again.'
                : 'Cancelled. These containers could not be started again: ' . implode(', ', $stuck) . '.';
            if ($unmerged !== []) {
                $message .= ' These virtual machines still use a temporary snapshot: ' . implode(', ', $unmerged) . '.';
            }
            return $this->finish($run, 'cancelled', $message);
        }

        $this->state->step('Saving the backup index');
        $manifest = Manifest::build($runId, $this->paths->version(), $manifestItems, $this->safeNetworks(), $this->autostart());
        foreach ($clients as $id => $client) {
            try {
                $forDest = $manifest;
                foreach ($forDest['items'] as &$mi) {
                    $mi['snapshot'] = $mi['snapshots'][$id] ?? '';
                    $mi['imageSnapshot'] = $mi['imageSnapshots'][$id] ?? '';
                    unset($mi['snapshots'], $mi['imageSnapshots']);
                }
                unset($mi);
                $forDest['items'] = array_values(array_filter($forDest['items'], static fn (array $i): bool => $i['snapshot'] !== ''));
                $json = json_encode($forDest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $saved = $client->backupDocument($runId, Manifest::ITEM_ID, Manifest::FILENAME, $json);
                $run['destinations'][$id]['manifest'] = $saved['snapshot'];
                $this->saveNotes($config, $id);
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
            if ($run['destinations'][$id]['manifest'] === '' || count(array_filter($run['items'], static fn (array $i): bool => !isset($i['snapshots'][$id]) || !empty($i['imageFailed'][$id]))) > 0) {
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
            } elseif ($itemId === FlashZip::ITEM_ID) {
                $todo[] = ['id' => $itemId, 'name' => 'Whole flash drive (ZIP)', 'paths' => [], 'excludes' => [], 'container' => null, 'mode' => 'live',
                    'manifest' => ['id' => $itemId, 'type' => $itemId, 'name' => 'Whole flash drive (ZIP)', 'paths' => []]];
            } elseif ($itemId === 'vms') {
                $todo[] = ['id' => 'vms', 'name' => 'Virtual machine definitions', 'paths' => [$this->paths->libvirtDir], 'excludes' => $item['excludes'],
                    'container' => null, 'mode' => 'live',
                    'manifest' => ['id' => 'vms', 'type' => 'vms', 'name' => 'Virtual machine definitions', 'paths' => [$this->paths->libvirtDir]]];
            } elseif (str_starts_with($itemId, 'folder:')) {
                $name = (string) ($item['name'] ?? basename((string) ($item['paths'][0] ?? $itemId)));
                $todo[] = ['id' => $itemId, 'name' => $name, 'paths' => $item['paths'], 'excludes' => $item['excludes'],
                    'container' => null, 'mode' => 'live',
                    'manifest' => ['id' => $itemId, 'type' => 'folder', 'name' => $name, 'paths' => $item['paths']]];
            } elseif (str_starts_with($itemId, 'vm:')) {
                $name = substr($itemId, strlen('vm:'));
                // Its paths are the disk files, found when the snapshot is taken.
                $todo[] = ['id' => $itemId, 'name' => $name, 'paths' => [], 'excludes' => [], 'container' => null, 'mode' => 'live', 'vm' => $name,
                    'manifest' => ['id' => $itemId, 'type' => 'vm', 'name' => $name, 'paths' => []]];
            } else {
                $name = substr($itemId, strlen('container:'));
                $c = $live[$name] ?? null;
                $template = $this->paths->templatesDir . '/my-' . $name . '.xml';
                $todo[] = ['id' => $itemId, 'name' => $name, 'paths' => $item['paths'], 'excludes' => $item['excludes'],
                    'container' => $c === null ? null : $name, 'missing' => $c === null, 'mode' => $item['mode'], 'dockerDown' => $live === null,
                    // The image the container really runs, which need not be what its name points at now.
                    // Unless Docker says the image can be downloaded again, it is taken to exist only here.
                    'saveImage' => $c !== null && ($c['image'] ?? '') !== ''
                        && (($item['image'] ?? 'auto') === 'always' || (($item['image'] ?? 'auto') === 'auto' && ($c['localImage'] ?? null) !== false))
                        ? (($c['imageId'] ?? '') ?: $c['image']) : '',
                    'manifest' => [
                        'id' => $itemId, 'type' => 'container', 'name' => $name, 'paths' => $item['paths'],
                        'container' => [
                            'image' => $c['image'] ?? '',
                            'running' => $c['running'] ?? false,
                            'network' => $c['network'] ?? '',
                            'ip' => $c['ip'] ?? '',
                            'templateXml' => is_file($template) ? (string) file_get_contents($template) : '',
                            'localImage' => ($c['localImage'] ?? null) !== false,
                            'imageId' => $c['imageId'] ?? '',
                            // Only a container without a template needs its settings saved to be created again.
                            'spec' => is_file($template) ? null : ($c['spec'] ?? null),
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
        if ($item['id'] === FlashZip::ITEM_ID) {
            return $this->saveFlashZip($item, $clients, $runId);
        }
        if (!isset($item['vm'])) {
            return $this->copyItem($item, $config, $clients, $runId);
        }
        $name = (string) $item['vm'];
        $failed = ['id' => $item['id'], 'name' => $item['name'], 'status' => 'failed', 'message' => '', 'snapshots' => [],
            'bytesAdded' => 0, 'bytesTotal' => 0, 'files' => 0, 'paths' => []];
        if ($this->snapshots === null) {
            return array_merge($failed, ['message' => 'Virtual machines cannot be backed up on this server.']);
        }
        try {
            $frozen = $this->snapshots->freeze($name);
        } catch (Throwable $e) {
            $this->state->log("{$item['name']}: {$e->getMessage()}");
            return array_merge($failed, ['message' => $e->getMessage()]);
        }
        $problems = [];
        try {
            $absent = array_values(array_filter($frozen['paths'], static fn (string $p): bool => !is_file($p)));
            // Part of a disk is no disk at all, so nothing is saved rather than something unusable.
            $record = $absent === []
                ? $this->copyItem(array_merge($item, ['paths' => $frozen['paths']]), $config, $clients, $runId)
                : array_merge($failed, ['message' => 'Part of its disk is missing: ' . implode(', ', $absent) . '.']);
        } finally {
            // Whatever happened to the copy, the machine must not be left on its snapshot.
            $problems = $this->snapshots->thaw($name, $frozen['frozen']);
        }
        if (!$frozen['wasRunning'] && $record['status'] !== 'failed' && $this->snapshots->startedMeanwhile($name)) {
            // A copy of a disk that changed underneath it is worth nothing, and must not count towards removing older ones.
            $record['status'] = 'failed';
            $record['snapshots'] = [];
            $record['message'] = 'The machine was started while it was being copied, so this copy was thrown away. It is copied again at the next backup.';
        }
        $record['manifest'] = ['vm' => ['xml' => $frozen['xml'], 'running' => $frozen['wasRunning'], 'autostart' => $frozen['autostart'], 'disks' => $frozen['disks']]];
        $warnings = array_merge($frozen['notes'], $problems);
        foreach ($warnings as $line) {
            $this->state->log("{$item['name']}: $line");
        }
        if ($record['status'] === 'failed') {
            $this->state->log("{$item['name']}: {$record['message']}");
        }
        if ($warnings !== [] && $record['status'] === 'success') {
            $record['status'] = 'warning';
        }
        if (array_filter($problems, static fn (string $p): bool => str_starts_with($p, 'IMPORTANT')) !== []) {
            $record['snapshotStuck'] = true;
        }
        $record['message'] = trim(implode(' ', array_unique(array_merge([$record['message']], $warnings, $frozen['info']))));
        return $record;
    }

    /**
     * Streams the whole flash drive into each destination as one ZIP.
     *
     * @param array<string,mixed>  $item
     * @param array<string,Restic> $clients
     * @return array<string,mixed>
     */
    private function saveFlashZip(array $item, array $clients, string $runId): array
    {
        $record = ['id' => $item['id'], 'name' => $item['name'], 'status' => 'success', 'message' => '', 'snapshots' => [],
            'bytesAdded' => 0, 'bytesTotal' => 0, 'files' => 0, 'paths' => []];
        $notes = [];
        $zip = new FlashZip($this->paths);
        foreach ($clients as $destId => $client) {
            if (($this->cancelled)()) {
                break;
            }
            $save = fn (): array => $client->backupOutput($runId, $item['id'], FlashZip::FILENAME, $zip->command(), fn (array $p) => $this->state->progress($p), $zip->folder());
            try {
                try {
                    $saved = $save();
                } catch (Throwable $e) {
                    if (!$this->zipWasSpoilt($e)) {
                        throw $e;
                    }
                    $this->state->log("{$item['name']}: {$e->getMessage()} Trying once more.");
                    $saved = $save();
                }
                $record['snapshots'][$destId] = $saved['snapshot'];
                $record['bytesAdded'] += $saved['bytesAdded'];
                $record['bytesTotal'] = max($record['bytesTotal'], $saved['bytesTotal']);
                $record['files'] = 1;
            } catch (Throwable $e) {
                $message = $e->getMessage() . ($this->zipWasSpoilt($e) ? ' If this keeps happening, the USB stick may be failing.' : '');
                $this->state->log("{$item['name']}: $message");
                $notes[] = $message;
            }
        }
        if ($record['snapshots'] === []) {
            $record['status'] = 'failed';
        } elseif (count($record['snapshots']) < count($clients)) {
            $record['status'] = 'warning';
        }
        $record['message'] = implode(' ', array_unique($notes));
        return $record;
    }

    /**
     * Unraid writes to the stick at any time, and a file that vanishes while the ZIP is made spoils it.
     * That is worth a second try. A problem with the storage, or a cancelled backup, is not.
     */
    private function zipWasSpoilt(Throwable $e): bool
    {
        return str_starts_with($e->getMessage(), Restic::COMMAND_FAILED) && !($this->cancelled)();
    }

    /**
     * Leaves instructions beside the backups. The backup is complete without them, so a failure is only logged.
     *
     * @param array<string,mixed> $config
     */
    private function saveNotes(array $config, string $destinationId): void
    {
        foreach ($config['destinations'] as $dest) {
            if ($this->notes === null || (string) $dest['id'] !== $destinationId) {
                continue;
            }
            try {
                $this->notes->save($dest);
            } catch (Throwable $e) {
                $this->state->log("The restore instructions could not be saved to {$dest['name']}: {$e->getMessage()}");
            }
        }
    }

    /**
     * Copies one item's paths to every destination, stopping its container first when asked to.
     *
     * @param array<string,mixed>  $item
     * @param array<string,mixed>  $config
     * @param array<string,Restic> $clients
     * @return array<string,mixed>
     */
    private function copyItem(array $item, array $config, array $clients, string $runId): array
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
        if ($item['paths'] === [] && ($item['saveImage'] ?? '') !== '') {
            // A container that keeps nothing outside itself: its image is all there is to save.
            $notes = $this->saveImage($item, $clients, $runId, $record);
            $record['snapshots'] = $record['imageSnapshots'];
            $record['status'] = $record['snapshots'] === [] ? 'failed' : ($notes !== [] ? 'warning' : 'success');
            $record['message'] = implode(' ', array_unique($notes));
            return $record;
        }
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
        $info = [];
        try {
            $live = $item['container'] !== null && $item['mode'] === 'stop' ? $this->find($item['container']) : null;
            if ($live !== null && $live['running'] && Inventory::isNameserver($live['ip'], $this->paths->resolvConf)) {
                $info[] = 'This container is this server\'s DNS, so it was copied while running: stopping it would cut the backup off from its storage.';
                $this->state->log("{$item['name']} provides DNS for this server, so it is copied while running");
            } elseif ($live !== null && $live['running']) {
                $this->state->log("Stopping {$item['name']}");
                $this->journal->stopped($item['container']);
                $stopped = true;
                $this->containers->stop($item['container'], (int) $config['limits']['stopTimeout']);
                if (!$this->reachable($clients)) {
                    // Whatever this container does for the network, the backup cannot run without it.
                    $this->state->log("The storage cannot be reached with {$item['name']} stopped, so it is started again and copied while running");
                    $this->containers->start($item['container']);
                    $this->journal->started($item['container']);
                    $stopped = false;
                    $info[] = 'The storage could not be reached with this container stopped, so it was copied while running.';
                    // Give it a moment to answer again before the upload starts.
                    for ($wait = 0; $wait < 40 && !$this->reachable($clients); $wait++) {
                        usleep(500_000);
                    }
                }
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

        if (($item['saveImage'] ?? '') !== '' && $record['snapshots'] !== []) {
            // After the container is running again: saving its image does not need it stopped.
            $notes = array_merge($notes, $this->saveImage($item, array_intersect_key($clients, $record['snapshots']), $runId, $record));
        }

        if ($record['snapshots'] === []) {
            $record['status'] = 'failed';
        } elseif ($notes !== [] || count($record['snapshots']) < count($clients)) {
            $record['status'] = 'warning';
        }
        $record['message'] = implode(' ', array_unique(array_merge($notes, $info)));
        return $record;
    }

    /**
     * Streams a container's image into each destination. Adds what was saved to the record.
     *
     * @param array<string,mixed>  $item
     * @param array<string,Restic> $clients
     * @param array<string,mixed>  $record
     * @return list<string> what went wrong, for the user
     */
    private function saveImage(array $item, array $clients, string $runId, array &$record): array
    {
        $notes = [];
        $record['imageSnapshots'] = [];
        foreach ($clients as $destId => $client) {
            if (($this->cancelled)()) {
                break;
            }
            try {
                $this->state->log("Saving the image of {$item['name']}");
                $saved = $client->backupOutput($runId, 'image:' . $item['name'], self::IMAGE_FILE, $this->containers->saveImageCommand((string) $item['saveImage']), fn (array $p) => $this->state->progress($p));
                $record['imageSnapshots'][$destId] = $saved['snapshot'];
                $record['bytesAdded'] += $saved['bytesAdded'];
                $record['imageBytesAdded'] = ($record['imageBytesAdded'] ?? 0) + $saved['bytesAdded'];
            } catch (Throwable $e) {
                // Older runs may hold the only copy of this image, so they are not removed from here today.
                $record['imageFailed'][$destId] = true;
                $notes[] = 'Its image could not be saved: ' . $e->getMessage();
                $this->state->log("{$item['name']}: its image could not be saved: {$e->getMessage()}");
            }
        }
        return $notes;
    }

    /**
     * True when every internet destination's host name can still be looked up.
     * The answer changes as containers stop and start.
     *
     * @param array<string,Restic> $clients
     * @phpstan-impure
     */
    private function reachable(array $clients): bool
    {
        $hosts = [];
        foreach ($clients as $client) {
            if ($client->host() !== '') {
                $hosts[] = $client->host();
            }
        }
        return ($this->resolves)(array_values(array_unique($hosts)));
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

    /**
     * @return array{name:string,image:string,running:bool,mounts:list<array{source:string,destination:string}>,network:string,ip:string}|null
     */
    private function find(string $name): ?array
    {
        foreach ($this->containers->containers() as $c) {
            if ($c['name'] === $name) {
                return $c;
            }
        }
        return null;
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
