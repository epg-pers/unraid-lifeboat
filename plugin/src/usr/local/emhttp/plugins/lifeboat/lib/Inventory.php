<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ContainerHost;
use Throwable;

/**
 * Lists everything on this server that Lifeboat can back up.
 */
final class Inventory
{
    public function __construct(private readonly Paths $paths, private readonly ContainerHost $containers)
    {
    }

    /**
     * @return array{items:list<array<string,mixed>>,dockerError:string}
     */
    public function items(): array
    {
        $items = [[
            'id' => 'flash',
            'type' => 'flash',
            'name' => 'Unraid settings (flash drive)',
            'detail' => 'Array layout, shares, Docker templates, plugins and the licence key.',
            'available' => is_dir($this->paths->flashConfig),
            'recommended' => true,
        ]];
        $items[] = [
            'id' => 'vms',
            'type' => 'vms',
            'name' => 'Virtual machine definitions',
            'detail' => 'The settings of each virtual machine. Virtual disks are not included.',
            'available' => is_dir($this->paths->libvirtDir),
            'recommended' => true,
        ];
        $dockerError = '';
        try {
            foreach ($this->containers->containers() as $c) {
                $split = self::splitMounts($c['mounts']);
                $items[] = [
                    'id' => 'container:' . $c['name'],
                    'type' => 'container',
                    'name' => $c['name'],
                    'detail' => $c['image'],
                    'available' => true,
                    'running' => $c['running'],
                    'recommended' => $split['data'] !== [],
                    'dataPaths' => $split['data'],
                    'otherPaths' => $split['other'],
                ];
            }
        } catch (Throwable $e) {
            $dockerError = $e->getMessage();
        }
        return ['items' => $items, 'dockerError' => $dockerError];
    }

    /**
     * Separates a container's own data folders (under an appdata share) from
     * everything else it mounts, such as media libraries.
     *
     * @param list<array{source:string,destination:string}> $mounts
     * @return array{data:list<string>,other:list<string>}
     */
    public static function splitMounts(array $mounts): array
    {
        $data = [];
        $other = [];
        foreach ($mounts as $mount) {
            $source = rtrim($mount['source'], '/');
            if (preg_match('#^/mnt/[^/]+/appdata/[^/]+#', $source) === 1) {
                $data[] = $source;
            } elseif (preg_match('#^/mnt/[^/]+/[^/]+#', $source) === 1) {
                $other[] = $source;
            }
        }
        return ['data' => self::dropNested($data), 'other' => self::dropNested($other)];
    }

    /**
     * Removes folders that sit inside another folder in the list.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public static function dropNested(array $paths): array
    {
        $paths = array_values(array_unique($paths));
        sort($paths);
        $kept = [];
        foreach ($paths as $path) {
            foreach ($kept as $parent) {
                if (str_starts_with($path . '/', $parent . '/')) {
                    continue 2;
                }
            }
            $kept[] = $path;
        }
        return $kept;
    }
}
