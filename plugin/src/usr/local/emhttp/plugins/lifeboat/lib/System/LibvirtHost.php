<?php

declare(strict_types=1);

namespace Lifeboat\System;

use RuntimeException;

final class LibvirtHost implements VmHost
{
    private const QUICK = 60;
    /** Merging a snapshot is limited by how much the machine wrote during its backup. */
    private const MERGE = 3600;

    public function __construct(private readonly Runner $runner)
    {
    }

    public function defined(): array
    {
        $result = $this->runner->run(['virsh', 'list', '--all', '--name'], [], null, null, self::QUICK);
        if (!$result->ok()) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode("\n", $result->stdout)), static fn (string $n): bool => $n !== ''));
    }

    public function define(string $xmlFile): void
    {
        $this->must(['virsh', 'define', $xmlFile], 'Could not register the virtual machine');
    }

    public function running(string $name): bool
    {
        $result = $this->runner->run(['virsh', 'domstate', $name], [], null, null, self::QUICK);
        // A paused machine still has its disks open, so it is treated like a running one.
        return $result->ok() && !in_array(trim($result->stdout), ['shut off', 'crashed', ''], true);
    }

    public function xml(string $name): string
    {
        return $this->must(['virsh', 'dumpxml', '--inactive', '--security-info', $name], 'Could not read the virtual machine')->stdout;
    }

    public function autostarts(string $name): bool
    {
        $result = $this->runner->run(['virsh', 'dominfo', $name], [], null, null, self::QUICK);
        return $result->ok() && preg_match('/^Autostart:\s+enable/mi', $result->stdout) === 1;
    }

    public function disks(string $name): array
    {
        $result = $this->must(['virsh', 'domblklist', '--details', $name], 'Could not list the virtual disks');
        return self::parseDisks($result->stdout);
    }

    /**
     * @return list<array{target:string,source:string,file:bool}>
     */
    public static function parseDisks(string $table): array
    {
        $disks = [];
        foreach (explode("\n", $table) as $line) {
            // Columns: type, device, target, source. Only the source may contain spaces.
            if (preg_match('/^\s*(\S+)\s+(\S+)\s+(\S+)\s+(.+?)\s*$/', $line, $m) !== 1 || $m[2] !== 'disk' || $m[4] === '-') {
                continue;
            }
            $disks[] = ['target' => $m[3], 'source' => $m[4], 'file' => $m[1] === 'file'];
        }
        return $disks;
    }

    public function chain(string $file): array
    {
        // -U reads the image while a running machine has it open.
        $result = $this->must(['qemu-img', 'info', '-U', '--backing-chain', '--output=json', $file], 'Could not read the virtual disk');
        $files = [];
        foreach ((array) json_decode($result->stdout, true) as $image) {
            if (is_array($image) && isset($image['filename']) && is_string($image['filename'])) {
                $files[] = $image['filename'];
            }
        }
        if ($files === []) {
            throw new RuntimeException("Could not read the virtual disk $file.");
        }
        return $files;
    }

    public function agent(string $name): bool
    {
        return $this->runner->run(['virsh', 'qemu-agent-command', '--timeout', '5', $name, '{"execute":"guest-ping"}'], [], null, null, 30)->ok();
    }

    public function snapshot(string $name, array $overlays, bool $quiesce): void
    {
        // No metadata: the snapshot is temporary and must not appear in Unraid's own snapshot list.
        $argv = ['virsh', 'snapshot-create-as', $name, 'lifeboat', '--disk-only', '--atomic', '--no-metadata'];
        if ($quiesce) {
            $argv[] = '--quiesce';
        }
        $targets = array_keys($overlays);
        foreach ($this->disks($name) as $disk) {
            if (!in_array($disk['target'], $targets, true)) {
                array_push($argv, '--diskspec', $disk['target'] . ',snapshot=no');
            }
        }
        foreach ($overlays as $target => $file) {
            // Commas separate the options, so one inside a file name is doubled.
            array_push($argv, '--diskspec', $target . ',snapshot=external,file=' . str_replace(',', ',,', $file));
        }
        $this->must($argv, 'Could not take a snapshot of the virtual machine', self::QUICK * 5);
    }

    public function merge(string $name, string $target, string $into): void
    {
        $this->must(
            ['virsh', 'blockcommit', $name, $target, '--base', $into, '--active', '--pivot', '--wait'],
            'Could not merge the snapshot back into the virtual disk',
            self::MERGE
        );
    }

    public function stop(string $name, int $timeoutSeconds): void
    {
        $this->runner->run(['virsh', 'shutdown', $name], [], null, null, self::QUICK);
        for ($waited = 0; $waited < $timeoutSeconds && $this->running($name); $waited += 2) {
            sleep(2);
        }
        if ($this->running($name)) {
            $this->must(['virsh', 'destroy', $name], 'Could not stop the virtual machine');
        }
    }

    public function start(string $name): void
    {
        $this->must(['virsh', 'start', $name], 'Could not start the virtual machine', self::QUICK * 2);
    }

    public function setAutostart(string $name, bool $on): void
    {
        $this->must($on ? ['virsh', 'autostart', $name] : ['virsh', 'autostart', '--disable', $name], 'Could not change autostart');
    }

    /**
     * @param list<string> $argv
     */
    private function must(array $argv, string $what, int $timeout = self::QUICK): ProcResult
    {
        $result = $this->runner->run($argv, [], null, null, $timeout);
        if (!$result->ok()) {
            throw new RuntimeException($what . ': ' . $result->errorLine());
        }
        return $result;
    }
}
