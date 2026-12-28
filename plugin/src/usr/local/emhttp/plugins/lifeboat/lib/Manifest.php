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
     * @return array<string,mixed>
     */
    public static function parse(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['version'], $data['items']) || !is_array($data['items'])) {
            throw new InvalidArgumentException('This backup has no readable manifest.');
        }
        if ((int) $data['version'] > self::VERSION) {
            throw new InvalidArgumentException('This backup was made by a newer version of Lifeboat. Update the plugin first.');
        }
        $data['networks'] = (array) ($data['networks'] ?? []);
        $data['autostart'] = (array) ($data['autostart'] ?? []);
        return $data;
    }

    private static function unraidVersion(): string
    {
        $ini = @parse_ini_file('/etc/unraid-version');
        return is_array($ini) ? (string) ($ini['version'] ?? '') : '';
    }
}
