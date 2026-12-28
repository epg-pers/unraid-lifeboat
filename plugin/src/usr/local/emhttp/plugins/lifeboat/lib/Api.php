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

    public function __construct(private readonly App $app)
    {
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
            'version' => $this->app->paths->version(),
            'engineReady' => is_executable($this->app->paths->resticBin),
            'config' => $this->app->config->redact($config),
            'providers' => $this->app->providers->all(),
            'items' => $inventory['items'],
            'dockerError' => $inventory['dockerError'],
            'job' => JobState::read($this->app->paths),
            'history' => array_slice($this->app->history->all(), 0, 30),
            'nextBackup' => Schedule::next($config, time()),
            'lastGoodBackup' => $this->app->history->lastSuccessfulBackup()['finished'] ?? null,
            'maintenance' => Files::readJson($this->app->paths->maintenanceFile()) ?? new \stdClass(),
            'flashCategories' => RestoreJob::FLASH_CATEGORIES,
            'hostname' => (string) gethostname(),
            'minPasswordLength' => Config::MIN_PASSWORD_LENGTH,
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
        $saved = $this->app->config->save($this->app->config->mergeSecrets($incoming, $stored));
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
        if (!$restic->exists()) {
            return ['ok' => true, 'hasBackups' => false, 'message' => 'Connected. There are no backups here yet.'];
        }
        if ($password === '') {
            return ['ok' => true, 'hasBackups' => true, 'message' => 'Connected. This destination already holds Lifeboat backups.'];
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
        $manifest = Manifest::parse($restic->dump(self::snapshotId($payload), '/' . Manifest::FILENAME));
        $live = [];
        foreach ($this->app->inventory->items()['items'] as $item) {
            $live[$item['id']] = true;
        }
        $items = [];
        foreach ($manifest['items'] as $item) {
            $items[] = [
                'id' => $item['id'], 'type' => $item['type'], 'name' => $item['name'], 'paths' => $item['paths'],
                'image' => $item['container']['image'] ?? '',
                'presentHere' => isset($live[$item['id']]),
                'hasTemplate' => ($item['container']['templateXml'] ?? '') !== '',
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
        $adopt = !empty($payload['adoptConfig']);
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
        Files::writeJson($cacheFile, $result);
        return $result;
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
            $destinations[] = ['name' => $dest['name'], 'provider' => $def['name'], 'fields' => $fields];
        }
        return ['hostname' => (string) gethostname(), 'created' => time(), 'password' => $config['password'],
            'destinations' => $destinations, 'version' => $this->app->paths->version()];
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
        @unlink($this->app->paths->jobFile());
        $command = 'setsid ' . escapeshellarg($this->app->paths->pluginDir . '/bin/lifeboat-worker');
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        exec($command . ' >/dev/null 2>&1 &');
    }
}
