<?php

declare(strict_types=1);

namespace Lifeboat;

use InvalidArgumentException;

/**
 * Loads, validates and saves Lifeboat's settings.
 *
 * The file lives on the flash drive so it survives reboots and is itself backed up.
 */
final class Config
{
    public const VERSION = 1;
    public const MIN_PASSWORD_LENGTH = 12;
    public const CONTAINER_NAME = '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D';
    /** Virtual machine names may hold spaces. Commas are refused because they separate backup tags. */
    public const VM_NAME = '/^[A-Za-z0-9][A-Za-z0-9 _.+()-]{0,63}$/D';
    public const FOLDER_ID = '/^[a-z0-9-]{1,40}$/D';

    public function __construct(private readonly Paths $paths, private readonly Providers $providers)
    {
    }

    /**
     * @return array<string,mixed>
     */
    public static function defaults(): array
    {
        return [
            'version' => self::VERSION,
            'setupComplete' => false,
            'password' => '',
            'destinations' => [],
            'items' => [],
            'schedule' => ['enabled' => true, 'frequency' => 'daily', 'time' => '03:00', 'weekday' => 0],
            'retention' => ['daily' => 7, 'weekly' => 4, 'monthly' => 6],
            'limits' => ['uploadKbps' => 0, 'stopTimeout' => 60],
            'notify' => ['onSuccess' => false, 'onFailure' => true, 'staleDays' => 3],
            'verify' => ['checkWeekly' => true, 'testRestoreMonthly' => true],
        ];
    }

    public function exists(): bool
    {
        return is_file($this->paths->configFile());
    }

    /**
     * True when a settings file exists but cannot be understood. It must never
     * be mistaken for a fresh install: setting up again would choose a new password.
     */
    public function unreadable(): bool
    {
        return $this->exists() && Files::readJson($this->paths->configFile()) === null;
    }

    /**
     * @return array<string,mixed>
     */
    public function load(): array
    {
        $stored = Files::readJson($this->paths->configFile()) ?? [];
        $config = self::defaults();
        foreach ($config as $key => $default) {
            if (!array_key_exists($key, $stored)) {
                continue;
            }
            $config[$key] = is_array($default) && $default !== [] && !array_is_list($default) && is_array($stored[$key])
                ? array_merge($default, $stored[$key])
                : $stored[$key];
        }
        return $config;
    }

    /**
     * Validates and stores a complete configuration.
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed> the cleaned configuration as saved
     */
    public function save(array $config): array
    {
        $clean = $this->validate($config);
        Files::writeJson($this->paths->configFile(), $clean);
        return $clean;
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public function validate(array $config): array
    {
        $d = self::defaults();
        $clean = $d;
        $clean['setupComplete'] = !empty($config['setupComplete']);

        $password = (string) ($config['password'] ?? '');
        if ($password !== '' && strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new InvalidArgumentException('The encryption password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.');
        }
        if ($clean['setupComplete'] && $password === '') {
            throw new InvalidArgumentException('An encryption password is required.');
        }
        $clean['password'] = $password;

        $clean['destinations'] = [];
        $seen = [];
        foreach ((array) ($config['destinations'] ?? []) as $dest) {
            $dest = (array) $dest;
            $id = (string) ($dest['id'] ?? '');
            if (preg_match('/^[a-z0-9-]{1,40}$/', $id) !== 1 || isset($seen[$id])) {
                throw new InvalidArgumentException('Each destination needs a unique id.');
            }
            $seen[$id] = true;
            $provider = (string) ($dest['provider'] ?? '');
            $name = trim((string) ($dest['name'] ?? ''));
            $clean['destinations'][] = [
                'id' => $id,
                'name' => $name !== '' ? mb_substr($name, 0, 60) : (string) $this->providers->get($provider)['name'],
                'provider' => $provider,
                'enabled' => !array_key_exists('enabled', $dest) || !empty($dest['enabled']),
                'settings' => $this->providers->validate($provider, (array) ($dest['settings'] ?? [])),
            ];
        }
        if ($clean['setupComplete'] && $clean['destinations'] === []) {
            throw new InvalidArgumentException('At least one destination is required.');
        }

        $clean['items'] = [];
        foreach ((array) ($config['items'] ?? []) as $itemId => $item) {
            $itemId = (string) $itemId;
            $item = (array) $item;
            $type = self::itemType($itemId);
            $paths = [];
            foreach ((array) ($item['paths'] ?? []) as $path) {
                $paths[] = $type === 'folder' ? self::cleanFolder((string) $path, $this->paths->mountRoot) : self::cleanPath((string) $path);
            }
            if ($type === 'folder' && count($paths) !== 1) {
                throw new InvalidArgumentException('Each extra folder needs exactly one path.');
            }
            if ($type === 'vm') {
                $paths = []; // worked out from the machine at backup time
            }
            $excludes = [];
            foreach ((array) ($item['excludes'] ?? []) as $pattern) {
                $pattern = trim((string) $pattern);
                if ($pattern !== '' && preg_match('/[\x00-\x1f]/', $pattern) !== 1) {
                    $excludes[] = $pattern;
                }
            }
            $mode = (string) ($item['mode'] ?? 'stop');
            $clean['items'][$itemId] = [
                'enabled' => !empty($item['enabled']),
                'mode' => in_array($mode, ['stop', 'live'], true) ? $mode : 'stop',
                // auto: saved when the image exists only on this server.
                'image' => $type === 'container' && in_array($item['image'] ?? '', ['always', 'never'], true) ? $item['image'] : 'auto',
                'paths' => array_values(array_unique($paths)),
                'excludes' => array_values(array_unique($excludes)),
            ];
            if ($type === 'folder') {
                $name = trim((string) preg_replace('/[\x00-\x1f]/', '', (string) ($item['name'] ?? '')));
                $clean['items'][$itemId]['name'] = $name !== '' ? mb_substr($name, 0, 60) : basename($paths[0]);
            }
        }

        $s = array_merge($d['schedule'], (array) ($config['schedule'] ?? []));
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $s['time']) !== 1) {
            throw new InvalidArgumentException('The backup time must look like 03:00.');
        }
        $clean['schedule'] = [
            'enabled' => !empty($s['enabled']),
            'frequency' => in_array($s['frequency'], ['daily', 'weekly'], true) ? $s['frequency'] : 'daily',
            'time' => (string) $s['time'],
            'weekday' => self::clamp($s['weekday'], 0, 6),
        ];

        $r = array_merge($d['retention'], (array) ($config['retention'] ?? []));
        $clean['retention'] = [
            'daily' => self::clamp($r['daily'], 1, 365),
            'weekly' => self::clamp($r['weekly'], 0, 520),
            'monthly' => self::clamp($r['monthly'], 0, 240),
        ];

        $l = array_merge($d['limits'], (array) ($config['limits'] ?? []));
        $clean['limits'] = [
            'uploadKbps' => self::clamp($l['uploadKbps'], 0, 10_000_000),
            'stopTimeout' => self::clamp($l['stopTimeout'], 5, 600),
        ];

        $n = array_merge($d['notify'], (array) ($config['notify'] ?? []));
        $clean['notify'] = [
            'onSuccess' => !empty($n['onSuccess']),
            'onFailure' => !empty($n['onFailure']),
            'staleDays' => self::clamp($n['staleDays'], 0, 365),
        ];

        $v = array_merge($d['verify'], (array) ($config['verify'] ?? []));
        $clean['verify'] = [
            'checkWeekly' => !empty($v['checkWeekly']),
            'testRestoreMonthly' => !empty($v['testRestoreMonthly']),
        ];

        return $clean;
    }

    /**
     * The configuration with every secret blanked, safe to send to the browser.
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public function redact(array $config): array
    {
        $config['hasPassword'] = ($config['password'] ?? '') !== '';
        $config['password'] = '';
        foreach ($config['destinations'] as &$dest) {
            if (!$this->providers->has((string) ($dest['provider'] ?? ''))) {
                // A provider this version does not know: nothing in it can be shown safely.
                $dest['settings'] = [];
                $dest['unknownProvider'] = true;
                continue;
            }
            foreach ($this->providers->secretFields((string) $dest['provider']) as $key) {
                $dest['secretsSet'][$key] = ($dest['settings'][$key] ?? '') !== '';
                $dest['settings'][$key] = '';
            }
        }
        unset($dest);
        return $config;
    }

    /**
     * Fills blank secrets in an incoming configuration from the stored one,
     * so the browser never needs to hold them.
     *
     * @param array<string,mixed> $incoming
     * @param array<string,mixed> $stored
     * @return array<string,mixed>
     */
    public function mergeSecrets(array $incoming, array $stored): array
    {
        if (($incoming['password'] ?? '') === '') {
            $incoming['password'] = $stored['password'] ?? '';
        }
        $storedById = [];
        foreach ((array) ($stored['destinations'] ?? []) as $dest) {
            $storedById[(string) $dest['id']] = $dest;
        }
        foreach ((array) ($incoming['destinations'] ?? []) as $i => $dest) {
            $old = $storedById[(string) ($dest['id'] ?? '')] ?? null;
            if ($old === null || ($old['provider'] ?? '') !== ($dest['provider'] ?? '') || !$this->providers->has((string) ($dest['provider'] ?? ''))) {
                continue;
            }
            foreach ($this->providers->secretFields((string) $dest['provider']) as $key) {
                if (($dest['settings'][$key] ?? '') === '') {
                    $incoming['destinations'][$i]['settings'][$key] = $old['settings'][$key] ?? '';
                }
            }
        }
        return $incoming;
    }

    /**
     * The kind of thing an item id names. Throws for anything that is not a valid id.
     */
    public static function itemType(string $itemId): string
    {
        [$type, $rest] = array_pad(explode(':', $itemId, 2), 2, null);
        $ok = match ($type) {
            'flash', FlashZip::ITEM_ID, 'vms' => $rest === null,
            'container' => $rest !== null && preg_match(self::CONTAINER_NAME, $rest) === 1,
            'vm' => $rest !== null && preg_match(self::VM_NAME, $rest) === 1,
            'folder' => $rest !== null && preg_match(self::FOLDER_ID, $rest) === 1,
            default => false,
        };
        if (!$ok) {
            throw new InvalidArgumentException("Unknown item: $itemId");
        }
        return $type;
    }

    /**
     * An extra folder must sit inside a share or pool: nothing at the top of /mnt, and nothing outside it.
     *
     * @param string $root where shares and pools are mounted
     */
    public static function cleanFolder(string $path, string $root = '/mnt'): string
    {
        $path = self::cleanPath($path);
        if (preg_match('#^' . preg_quote($root, '#') . '/[^/]+/[^/]+#', $path) !== 1) {
            throw new InvalidArgumentException("$path cannot be backed up as an extra folder. Choose a folder inside a share, such as $root/user/documents.");
        }
        return $path;
    }

    public static function cleanPath(string $path): string
    {
        $path = rtrim(trim($path), '/');
        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1f]/', $path) === 1) {
            throw new InvalidArgumentException('Folders must be full paths starting with /');
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '..' || $part === '.') {
                throw new InvalidArgumentException("Folder $path is not allowed.");
            }
        }
        return $path;
    }

    private static function clamp(mixed $value, int $min, int $max): int
    {
        return max($min, min($max, (int) $value));
    }
}
