<?php

declare(strict_types=1);

namespace Lifeboat;

use InvalidArgumentException;
use RuntimeException;

/**
 * Everything the web UI can ask for. Each public action takes and returns plain arrays.
 */
final class Api
{
    private const STATS_TTL = 3600;

    /** @var (callable(list<string>):void)|null */
    private $launcher;

    /**
     * @param (callable(list<string>):void)|null $launcher replaces starting the real background worker, for tests
     */
    public function __construct(private readonly App $app, ?callable $launcher = null)
    {
        $this->launcher = $launcher;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function handle(string $action, array $payload): array
    {
        return match ($action) {
            'bootstrap' => $this->bootstrap(),
            'job' => ['job' => JobState::read($this->app->paths)],
            'saveConfig' => $this->saveConfig((array) ($payload['config'] ?? [])),
            'testDestination' => $this->testDestination($payload),
            'runBackup' => $this->runBackup(),
            'cancel' => $this->cancel(),
            'runs' => $this->runs($payload),
            'run' => $this->run($payload),
            'restore' => $this->restore($payload),
            'stats' => $this->stats((string) ($payload['destinationId'] ?? ''), !empty($payload['refresh'])),
            'recoveryKit' => $this->recoveryKit(),
            'browse' => $this->browse((string) ($payload['path'] ?? '')),
            'purgeFolder' => $this->purgeFolder((string) ($payload['itemId'] ?? ''), (string) ($payload['path'] ?? '')),
            'folderSizes' => $this->folderSizes(is_array($payload['paths'] ?? null) ? $payload['paths'] : []),
            'checkUpdate' => ['update' => $this->app->updater->check(!empty($payload['force']), time())],
            'update' => $this->update(),
            default => throw new InvalidArgumentException('Unknown request.'),
        };
    }

    /**
     * @return array<string,mixed>
     */
    private function bootstrap(): array
    {
        $config = $this->app->config->load();
        $inventory = $this->app->inventory->items();
        return [
            'configUnreadable' => $this->app->config->unreadable(),
            'version' => $this->app->paths->version(),
            'engineReady' => is_executable($this->app->paths->resticBin),
            'config' => $this->app->config->redact($config),
            'providers' => $this->app->providers->all(),
            'items' => $inventory['items'],
            'dockerError' => $inventory['dockerError'],
            'job' => JobState::read($this->app->paths),
            'history' => array_slice($this->app->history->all(), 0, 30),
            'usage' => $this->app->usage->all(),
            'nextBackup' => Schedule::next($config, time()),
            'lastGoodBackup' => $this->app->history->lastSuccessfulBackup()['finished'] ?? null,
            'maintenance' => Files::readJson($this->app->paths->maintenanceFile()) ?? new \stdClass(),
            'flashCategories' => RestoreJob::FLASH_CATEGORIES,
            'hostname' => (string) gethostname(),
            'minPasswordLength' => Config::MIN_PASSWORD_LENGTH,
            'update' => $this->app->updater->known(),
        ];
    }

    /**
     * @param array<string,mixed> $incoming
     * @return array<string,mixed>
     */
    private function saveConfig(array $incoming): array
    {
        $stored = $this->app->config->load();
        if (($stored['password'] ?? '') !== '' && ($incoming['password'] ?? '') !== '' && $incoming['password'] !== $stored['password']) {
            throw new InvalidArgumentException('The encryption password cannot be changed once backups exist. Existing backups can only be read with the original password.');
        }
        if ($this->app->config->unreadable()) {
            throw new InvalidArgumentException('The saved settings cannot be read, so they were not overwritten. Restore /boot/config/plugins/lifeboat/config.json from a flash backup, or delete it to start again.');
        }
        $merged = $this->app->config->mergeSecrets($incoming, $stored);
        if (($stored['password'] ?? '') === '' && ($merged['password'] ?? '') !== '') {
            $this->checkPasswordFits($merged);
        }
        $saved = $this->app->config->save($merged);
        $this->app->schedule->apply($saved);
        return ['config' => $this->app->config->redact($saved), 'nextBackup' => Schedule::next($saved, time())];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function testDestination(array $payload): array
    {
        [$destination, $password] = $this->resolveDestination($payload);
        $restic = $this->app->destinations->restic($destination, $password !== '' ? $password : 'connection-test-only');
        $found = $restic->probe();
        if ($found === Restic::MISSING) {
            return ['ok' => true, 'hasBackups' => false, 'message' => 'Connected. There are no backups here yet.'];
        }
        if ($password === '') {
            return ['ok' => true, 'hasBackups' => true, 'message' => 'Connected. This destination already holds backups. You will need the password they were made with.'];
        }
        if ($found === Restic::WRONG_PASSWORD) {
            throw new InvalidArgumentException('Connected, but the encryption password is wrong for the backups already stored here.');
        }
        $count = count($restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)]));
        return ['ok' => true, 'hasBackups' => true, 'message' => "Connected. Found $count backup" . ($count === 1 ? '' : 's') . ' here.'];
    }

    /**
     * @return array<string,mixed>
     */
    private function runBackup(): array
    {
        if (empty($this->app->config->load()['setupComplete'])) {
            throw new InvalidArgumentException('Finish setting up Lifeboat first.');
        }
        $this->spawn(['backup', '--trigger', 'manual']);
        return ['started' => true];
    }

    /**
     * @return array<string,mixed>
     */
    private function cancel(): array
    {
        $job = JobState::read($this->app->paths);
        if ($job !== null && $job['status'] === 'running') {
            Files::ensureDir($this->app->paths->stateDir);
            touch($this->app->paths->cancelFile());
        }
        return ['cancelling' => true];
    }

    /**
     * Lists the backup runs available at a destination, newest first.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function runs(array $payload): array
    {
        [$destination, $password] = $this->resolveDestination($payload, true);
        $restic = $this->app->destinations->restic($destination, $password);
        if (!$restic->exists()) {
            return ['runs' => []];
        }
        $runs = [];
        foreach (array_reverse($restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)])) as $snap) {
            $runs[] = ['snapshot' => $snap['id'], 'time' => strtotime($snap['time']) ?: 0];
        }
        return ['runs' => $runs];
    }

    /**
     * The contents of one backup run, without the bulky template text.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function run(array $payload): array
    {
        [$destination, $password] = $this->resolveDestination($payload, true);
        $restic = $this->app->destinations->restic($destination, $password);
        $manifest = Manifest::parse($restic->dump(self::snapshotId($payload), '/' . Manifest::FILENAME), $this->app->paths->mountRoot);
        $live = [];
        foreach ($this->app->inventory->items()['items'] as $item) {
            $live[$item['id']] = true;
        }
        $items = [];
        foreach ($manifest['items'] as $item) {
            $items[] = [
                'id' => $item['id'], 'type' => $item['type'], 'name' => $item['name'], 'paths' => $item['paths'],
                'image' => $item['container']['image'] ?? '',
                'presentHere' => $item['type'] === 'folder' ? is_dir((string) ($item['paths'][0] ?? '')) : isset($live[$item['id']]),
                'hasTemplate' => ($item['container']['templateXml'] ?? '') !== '' || ($item['vm']['xml'] ?? '') !== '',
                'hasSettings' => is_array($item['container']['spec'] ?? null),
                'hasImage' => ($item['imageSnapshot'] ?? '') !== '',
            ];
        }
        return ['created' => $manifest['created'] ?? '', 'hostname' => $manifest['hostname'] ?? '',
            'unraidVersion' => $manifest['unraidVersion'] ?? '', 'items' => $items];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function restore(array $payload): array
    {
        [$destination, $password] = $this->resolveDestination($payload, true);
        $items = array_values(array_filter(array_map('strval', (array) ($payload['items'] ?? []))));
        // Taking over the settings stored in a backup is only for a server that has none of its own.
        $adopt = !empty($payload['adoptConfig']) && empty($this->app->config->load()['setupComplete']);
        if ($items === [] && !$adopt) {
            throw new InvalidArgumentException('Choose at least one item to restore.');
        }
        $categories = array_values(array_intersect(array_map('strval', (array) ($payload['flashCategories'] ?? [])), array_keys(RestoreJob::FLASH_CATEGORIES)));
        Files::ensureDir($this->app->paths->stateDir);
        $requestFile = $this->app->paths->stateDir . '/restore-request-' . bin2hex(random_bytes(6)) . '.json';
        Files::writeJson($requestFile, [
            'destination' => $destination,
            'password' => $password,
            'manifestSnapshot' => self::snapshotId($payload),
            'items' => $items,
            'keepPrevious' => !empty($payload['keepPrevious']),
            'flashCategories' => $categories,
            'adoptConfig' => $adopt,
        ]);
        try {
            $this->app->schedule->apply($this->app->config->load()); // makes sure the recovery pass is scheduled
            $this->spawn(['restore', '--request', $requestFile]);
        } catch (RuntimeException $e) {
            @unlink($requestFile);
            throw $e;
        }
        return ['started' => true];
    }

    /**
     * @return array<string,mixed>
     */
    private function stats(string $destinationId, bool $refresh): array
    {
        $cacheFile = $this->app->paths->stateDir . '/stats-' . preg_replace('/[^a-z0-9-]/', '', $destinationId) . '.json';
        $cached = Files::readJson($cacheFile);
        if (!$refresh && $cached !== null && time() - (int) ($cached['at'] ?? 0) < self::STATS_TTL) {
            return $cached;
        }
        [$destination, $password] = $this->resolveDestination(['destinationId' => $destinationId], true);
        $restic = $this->app->destinations->restic($destination, $password);
        $stats = $restic->exists() ? $restic->stats() : ['bytes' => 0, 'snapshots' => 0];
        $pricing = $this->app->providers->get((string) $destination['provider'])['pricing'] ?? null;
        $gb = $stats['bytes'] / 1e9;
        $result = [
            'at' => time(),
            'bytes' => $stats['bytes'],
            'snapshots' => $stats['snapshots'],
            'monthlyUsd' => $pricing === null ? null : round(max(0, $gb - (float) ($pricing['freeGb'] ?? 0)) * (float) $pricing['storagePerGbMonthUsd'], 2),
        ];
        $job = JobState::read($this->app->paths);
        if ($job === null || $job['status'] !== 'running') {
            // A size measured during a job is already out of date.
            Files::writeJson($cacheFile, $result);
        }
        return $result;
    }

    /**
     * Installs the published version through Unraid's plugin manager.
     *
     * @return array<string,mixed>
     */
    private function update(): array
    {
        $command = $this->app->updater->command();
        Files::ensureDir($this->app->paths->stateDir);
        $lock = fopen($this->app->paths->lockFile(), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('A backup or restore is running. Update once it has finished.');
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        if ($this->launcher !== null) {
            ($this->launcher)($command);
            return ['started' => true];
        }
        // Detached: the update replaces the code answering this very request.
        Files::ensureDir($this->app->paths->logDir);
        exec('setsid ' . implode(' ', array_map('escapeshellarg', $command)) . ' >' . escapeshellarg($this->app->paths->logDir . '/update.log') . ' 2>&1 &');
        return ['started' => true];
    }

    /**
     * Lists the folders inside one folder, for choosing an extra folder to back up.
     * Only /mnt is offered: that is where shares and pools live.
     *
     * @return array<string,mixed>
     */
    private function browse(string $path): array
    {
        $root = (string) realpath($this->app->paths->mountRoot);
        $real = realpath($path === '' ? $root : Config::cleanPath($path));
        if ($root === '' || $real === false || !is_dir($real) || ($real !== $root && !str_starts_with($real, $root . '/'))) {
            throw new InvalidArgumentException('That folder cannot be opened.');
        }
        $folders = [];
        foreach (scandir($real) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_dir($real . '/' . $entry) && !is_link($real . '/' . $entry)) {
                $folders[] = $entry;
            }
        }
        natcasesort($folders);
        $selectable = true;
        try {
            Config::cleanFolder($real, $root);
        } catch (InvalidArgumentException) {
            $selectable = false;
        }
        return ['path' => $real, 'parent' => $real === $root ? null : dirname($real), 'selectable' => $selectable,
            'folders' => array_slice(array_values($folders), 0, 1000)];
    }

    /**
     * Takes one folder of a container out of every backup made so far.
     *
     * @return array<string,mixed>
     */
    private function purgeFolder(string $itemId, string $path): array
    {
        if (Config::itemType($itemId) !== 'container') {
            throw new InvalidArgumentException('Only a folder of a container can be removed from existing backups.');
        }
        $path = Config::cleanPath($path);
        $config = $this->app->config->load();
        if (empty($config['setupComplete'])) {
            throw new InvalidArgumentException('Lifeboat has not been set up yet.');
        }
        if (in_array($path, (array) ($config['items'][$itemId]['paths'] ?? []), true)) {
            // Otherwise tonight's backup would put it straight back.
            throw new InvalidArgumentException('That folder is still ticked for backup. Untick it and save the settings first.');
        }
        foreach ((array) ($config['items'][$itemId]['paths'] ?? []) as $kept) {
            if (PurgeJob::overlap((string) $kept, $path)) {
                // Removing it would take the kept folder's files too, or leave backups whose restore deletes what they do not hold.
                throw new InvalidArgumentException("That folder contains, or lies inside, $kept, which is still backed up. It cannot be removed on its own.");
            }
        }
        $this->spawn(['purge', '--item', $itemId, '--folder', $path]);
        return ['started' => true];
    }

    /**
     * How big the folders offered for backup are. Answers at once with what is known and has
     * the rest measured in the background; the page asks again until nothing is waiting.
     *
     * @param array<mixed> $paths
     * @return array<string,mixed>
     */
    private function folderSizes(array $paths): array
    {
        $wanted = [];
        foreach ($paths as $path) {
            if (is_string($path) && count($wanted) < FolderSizes::MOST) {
                $wanted[$path] = true;
            }
        }
        // A folder measured before was allowed then. Only new ones are checked, which means listing
        // the containers: too slow to repeat every time the page asks how the measuring is going.
        $new = $this->app->folderSizes->unknown(array_map('strval', array_keys($wanted)));
        if ($new !== []) {
            $offered = $this->offeredFolders();
            foreach ($new as $path) {
                if (!isset($offered[$path]) && !$this->couldBeAdded($path)) {
                    unset($wanted[$path]);
                }
            }
        }
        $known = $this->app->folderSizes->ask(array_map('strval', array_keys($wanted)), time());
        if ($known['queued']) {
            if ($this->launcher !== null) {
                ($this->launcher)(['measure']);
            } else {
                exec('setsid ' . escapeshellarg($this->app->paths->pluginDir . '/bin/lifeboat-worker') . ' measure >/dev/null 2>&1 &');
            }
        }
        return ['sizes' => $known['sizes']];
    }

    /**
     * The folders of every container, and those already chosen in the settings.
     *
     * @return array<string,true>
     */
    private function offeredFolders(): array
    {
        $offered = [];
        foreach ($this->app->inventory->items()['items'] as $item) {
            foreach (array_merge($item['dataPaths'] ?? [], $item['otherPaths'] ?? []) as $path) {
                $offered[(string) $path] = true;
            }
        }
        foreach ($this->app->config->load()['items'] ?? [] as $item) {
            foreach ($item['paths'] ?? [] as $path) {
                $offered[(string) $path] = true;
            }
        }
        return $offered;
    }

    /** Whether the folder chooser would accept this folder: one just added is not in the settings yet. */
    private function couldBeAdded(string $path): bool
    {
        $root = (string) realpath($this->app->paths->mountRoot);
        try {
            $real = realpath(Config::cleanFolder($path, $this->app->paths->mountRoot));
        } catch (InvalidArgumentException) {
            return false;
        }
        return $root !== '' && $real !== false && is_dir($real) && str_starts_with($real, $root . '/');
    }

    /**
     * Everything needed to restore from nothing. Contains secrets by design.
     *
     * @return array<string,mixed>
     */
    private function recoveryKit(): array
    {
        $config = $this->app->config->load();
        $destinations = [];
        foreach ($config['destinations'] as $dest) {
            $def = $this->app->providers->get((string) $dest['provider']);
            $fields = [];
            foreach ($def['fields'] as $field) {
                $fields[] = ['label' => $field['label'], 'value' => (string) ($dest['settings'][$field['key']] ?? '')];
            }
            $destinations[] = ['name' => $dest['name'], 'provider' => $def['name'], 'fields' => $fields, 'notes' => $this->app->notes->text($dest)];
        }
        return ['hostname' => (string) gethostname(), 'created' => time(), 'password' => $config['password'],
            'destinations' => $destinations, 'version' => $this->app->paths->version()];
    }

    /**
     * Finds the flash drive ZIP in one backup, ready to be sent to the browser.
     *
     * @param array<string,mixed> $payload
     * @return array{filename:string,bytes:int,send:\Closure(callable(string):void):void}
     */
    public function flashZip(array $payload): array
    {
        [$destination, $password] = $this->resolveDestination($payload, true);
        $restic = $this->app->destinations->restic($destination, $password);
        $manifest = Manifest::parse($restic->dump(self::snapshotId($payload), '/' . Manifest::FILENAME), $this->app->paths->mountRoot);
        foreach ($manifest['items'] as $item) {
            if ($item['type'] !== FlashZip::ITEM_ID) {
                continue;
            }
            $snapshot = (string) $item['snapshot'];
            // Named as Unraid names its own. Each part comes from storage, so only plain characters are kept.
            $plain = static fn (mixed $text, string $default): string => trim((string) preg_replace('/[^A-Za-z0-9.]+/', '_', (string) $text), '_.') ?: $default;
            return [
                'filename' => strtolower($plain($manifest['hostname'] ?? '', 'tower')) . '-v' . $plain($manifest['unraidVersion'] ?? '', 'unknown')
                    . '-flash-backup-' . date('Ymd-Hi', strtotime((string) ($manifest['created'] ?? '')) ?: time()) . '.zip',
                'bytes' => $restic->restoreSize($snapshot),
                'send' => static fn (callable $onChunk) => $restic->stream($snapshot, '/' . FlashZip::FILENAME, $onChunk),
            ];
        }
        throw new InvalidArgumentException('This backup does not hold a copy of the whole flash drive.');
    }

    /**
     * Finds the destination and password a request refers to: either a saved
     * destination by id, or one typed in during a disaster restore.
     *
     * @param array<string,mixed> $payload
     * @return array{0:array<string,mixed>,1:string}
     */
    private function resolveDestination(array $payload, bool $needPassword = false): array
    {
        $config = $this->app->config->load();
        $password = (string) ($payload['password'] ?? '');
        if (isset($payload['destination']) && is_array($payload['destination'])) {
            $merged = $this->app->config->mergeSecrets(['password' => $password, 'destinations' => [$payload['destination']]], $config);
            $dest = $merged['destinations'][0];
            $provider = (string) ($dest['provider'] ?? '');
            $destination = ['id' => (string) ($dest['id'] ?? 'new'), 'name' => (string) ($dest['name'] ?? ''), 'provider' => $provider,
                'settings' => $this->app->providers->validate($provider, (array) ($dest['settings'] ?? []))];
            // A typed password wins; otherwise fall back to the saved one.
            $password = $password !== '' ? $password : (string) $merged['password'];
        } else {
            $destination = null;
            foreach ($config['destinations'] as $dest) {
                if ($dest['id'] === ($payload['destinationId'] ?? '')) {
                    $destination = $dest;
                }
            }
            if ($destination === null) {
                throw new InvalidArgumentException('That destination no longer exists.');
            }
            $password = (string) $config['password'];
        }
        if ($needPassword && $password === '') {
            throw new InvalidArgumentException('Enter the encryption password.');
        }
        return [$destination, $password];
    }

    /**
     * Refuses a new password that cannot open backups already stored at a destination.
     * Without this the password would be locked in and every backup would fail.
     *
     * @param array<string,mixed> $config
     */
    private function checkPasswordFits(array $config): void
    {
        foreach ((array) ($config['destinations'] ?? []) as $dest) {
            if (!is_array($dest) || (array_key_exists('enabled', $dest) && empty($dest['enabled']))) {
                continue;
            }
            $restic = $this->app->destinations->restic($dest, (string) $config['password']);
            if ($restic->probe() === Restic::WRONG_PASSWORD) {
                throw new InvalidArgumentException(($dest['name'] ?? 'The destination') . ' already holds backups made with a different password. Enter that password, or choose an empty folder or bucket.');
            }
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function snapshotId(array $payload): string
    {
        $id = (string) ($payload['snapshot'] ?? '');
        if (preg_match('/^[0-9a-f]{8,64}$/', $id) !== 1) {
            throw new InvalidArgumentException('Choose a backup to restore from.');
        }
        return $id;
    }

    /**
     * Starts the background worker, detached from the web request.
     *
     * @param list<string> $args
     */
    private function spawn(array $args): void
    {
        if (!is_executable($this->app->paths->resticBin)) {
            throw new RuntimeException('The backup engine is not installed. Reinstall the Lifeboat plugin.');
        }
        Files::ensureDir($this->app->paths->stateDir);
        $lock = fopen($this->app->paths->lockFile(), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another backup or restore is already running.');
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        @unlink($this->app->paths->cancelFile());
        // Shown until the worker writes its own progress, so the UI never sees a gap.
        Files::writeJson($this->app->paths->jobFile(), ['id' => '', 'type' => $args[0], 'status' => 'running', 'starting' => time(),
            'started' => time(), 'finished' => null, 'pid' => 0, 'step' => 'Starting', 'itemIndex' => 0, 'itemCount' => 0,
            'percent' => 0, 'bytesDone' => 0, 'bytesTotal' => 0, 'log' => []]);
        if ($this->launcher !== null) {
            ($this->launcher)($args);
            return;
        }
        $command = 'setsid ' . escapeshellarg($this->app->paths->pluginDir . '/bin/lifeboat-worker');
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        exec($command . ' >/dev/null 2>&1 &');
    }
}
