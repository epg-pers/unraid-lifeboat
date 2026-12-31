<?php

declare(strict_types=1);

namespace Lifeboat;

use InvalidArgumentException;

/**
 * The manifest describes one backup run: what was saved, where each snapshot is,
 * and enough about each container to rebuild it on a new server.
 */
final class Manifest
{
    public const VERSION = 1;
    public const ITEM_ID = 'manifest';
    public const FILENAME = 'manifest.json';

    /**
     * @param list<array<string,mixed>> $items
     * @param list<array<string,mixed>> $networks
     * @param list<string>              $autostart
     * @return array<string,mixed>
     */
    public static function build(string $runId, string $lifeboatVersion, array $items, array $networks, array $autostart): array
    {
        return [
            'version' => self::VERSION,
            'runId' => $runId,
            'created' => gmdate('c'),
            'hostname' => (string) gethostname(),
            'unraidVersion' => self::unraidVersion(),
            'lifeboatVersion' => $lifeboatVersion,
            'items' => $items,
            'networks' => $networks,
            'autostart' => $autostart,
        ];
    }

    /**
     * @param string $mountRoot where shares and pools are mounted
     * @return array<string,mixed>
     */
    public static function parse(string $json, string $mountRoot = '/mnt'): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['version'], $data['items']) || !is_array($data['items'])) {
            throw new InvalidArgumentException('This backup has no readable manifest.');
        }
        if ((int) $data['version'] > self::VERSION) {
            throw new InvalidArgumentException('This backup was made by a newer version of Lifeboat. Update the plugin first.');
        }
        // A manifest comes from storage, so nothing in it is trusted to name a path or a container.
        $items = [];
        foreach ($data['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = (string) ($item['type'] ?? '');
            $name = (string) ($item['name'] ?? '');
            $snapshot = (string) ($item['snapshot'] ?? '');
            if (!in_array($type, ['flash', FlashZip::ITEM_ID, 'vms', 'container', 'vm', 'folder'], true) || preg_match('/^[0-9a-f]{8,64}$/', $snapshot) !== 1) {
                continue;
            }
            $id = match ($type) {
                'container', 'vm' => $type . ':' . $name,
                'folder' => (string) ($item['id'] ?? ''),
                default => $type,
            };
            try {
                if (Config::itemType($id) !== $type) {
                    continue;
                }
            } catch (InvalidArgumentException) {
                continue;
            }
            $paths = [];
            foreach ((array) ($item['paths'] ?? []) as $path) {
                $paths[] = $type === 'folder' ? Config::cleanFolder((string) $path, $mountRoot) : Config::cleanPath((string) $path);
            }
            $item['id'] = $id;
            $item['imageSnapshot'] = preg_match('/^[0-9a-f]{8,64}$/', (string) ($item['imageSnapshot'] ?? '')) === 1 ? (string) $item['imageSnapshot'] : '';
            if ($type === 'container') {
                $item['container'] = is_array($item['container'] ?? null) ? $item['container'] : [];
                $item['container']['spec'] = is_array($item['container']['spec'] ?? null) ? $item['container']['spec'] : null;
            }
            $item['paths'] = $paths;
            $item['excludes'] = array_values(array_map('strval', (array) ($item['excludes'] ?? [])));
            $items[] = $item;
        }
        $data['items'] = $items;
        $networks = [];
        foreach ((array) ($data['networks'] ?? []) as $network) {
            if (is_array($network) && preg_match(Config::CONTAINER_NAME, (string) ($network['name'] ?? '')) === 1) {
                $networks[] = $network;
            }
        }
        $data['networks'] = $networks;
        $data['autostart'] = array_values(array_map('strval', (array) ($data['autostart'] ?? [])));
        return $data;
    }

    private static function unraidVersion(): string
    {
        $ini = @parse_ini_file('/etc/unraid-version');
        return is_array($ini) ? (string) ($ini['version'] ?? '') : '';
    }
}
