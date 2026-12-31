<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ContainerHost;
use Lifeboat\System\VmHost;
use Throwable;

/**
 * Lists everything on this server that Lifeboat can back up.
 */
final class Inventory
{
    public function __construct(private readonly Paths $paths, private readonly ContainerHost $containers, private readonly ?VmHost $vms = null)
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
            'id' => FlashZip::ITEM_ID,
            'type' => FlashZip::ITEM_ID,
            'name' => 'Whole flash drive (ZIP)',
            'detail' => 'Everything on the USB stick, including Unraid itself, to make a replacement stick from. About 1 GB the first time, then only what changed.',
            'available' => FlashZip::available($this->paths),
            'recommended' => true,
        ];
        $items[] = [
            'id' => 'vms',
            'type' => 'vms',
            'name' => 'Virtual machine definitions',
            'detail' => 'The settings of each virtual machine. To include a machine\'s disks, tick the machine itself.',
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
                    'recommended' => $split['data'] !== [] || ($c['localImage'] ?? false) === true,
                    // Stopping the server's own DNS would cut the backup off from its storage.
                    'keepRunning' => self::isNameserver($c['ip'], $this->paths->resolvConf),
                    'localImage' => !empty($c['localImage']),
                    'imageSize' => (int) ($c['imageSize'] ?? 0),
                    'hasTemplate' => is_file($this->paths->templatesDir . '/my-' . $c['name'] . '.xml'),
                    'dataPaths' => $split['data'],
                    'otherPaths' => $split['other'],
                ];
            }
        } catch (Throwable $e) {
            $dockerError = $e->getMessage();
        }
        foreach ($this->machines() as $machine) {
            $items[] = $machine;
        }
        return ['items' => $items, 'dockerError' => $dockerError];
    }

    /**
     * One item per virtual machine with disk files. Never ticked by default: the disks are large.
     *
     * @return list<array<string,mixed>>
     */
    private function machines(): array
    {
        $items = [];
        try {
            $names = $this->vms?->defined() ?? [];
        } catch (Throwable) {
            return []; // the VM service is off or not answering: there is nothing to offer
        }
        foreach ($names as $name) {
            if (preg_match(Config::VM_NAME, $name) !== 1) {
                continue;
            }
            try {
                $bytes = 0;
                $files = 0;
                foreach ($this->vms->disks($name) as $disk) {
                    if ($disk['file']) {
                        $files++;
                        $bytes += (int) @filesize($disk['source']);
                    }
                }
                if ($files === 0) {
                    continue;
                }
                $items[] = [
                    'id' => 'vm:' . $name,
                    'type' => 'vm',
                    'name' => $name,
                    'detail' => 'Virtual machine with ' . ($files === 1 ? 'one virtual disk' : "$files virtual disks") . '. Copied while it keeps running.',
                    'available' => true,
                    'running' => $this->vms->running($name),
                    'recommended' => false,
                    'sizeBytes' => $bytes,
                ];
            } catch (Throwable) {
                continue; // one machine that cannot be read must not hide the others
            }
        }
        return $items;
    }

    /**
     * True when this server looks up names through the given address.
     */
    public static function isNameserver(string $ip, string $resolvConf): bool
    {
        if ($ip === '') {
            return false;
        }
        foreach (@file($resolvConf, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*nameserver\s+(\S+)/', $line, $m) === 1 && $m[1] === $ip) {
                return true;
            }
        }
        return false;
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
