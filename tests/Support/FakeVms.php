<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Support;

use Lifeboat\System\VmHost;
use RuntimeException;

/**
 * Pretends to be libvirt. A snapshot creates the overlay file and points the
 * disk at it; a merge appends whatever was written to the overlay onto the disk.
 */
final class FakeVms implements VmHost
{
    /** @var list<string> */
    public array $names = [];
    /** @var array<string,array{running:bool,autostart:bool,agent:bool,xml:string,disks:array<string,string>,passthrough:int}> */
    public array $machines = [];
    /** @var array<string,string> overlay file => the image under it */
    public array $backing = [];
    /** @var list<string> */
    public array $calls = [];
    public bool $failSnapshot = false;
    public bool $failQuiesce = false;
    public bool $failMerge = false;
    public bool $failStart = false;

    /**
     * @param array<string,string> $disks target => image file
     */
    public function add(string $name, array $disks, bool $running = true, string $nvram = '', bool $agent = true, bool $autostart = false): void
    {
        $this->names[] = $name;
        $this->machines[$name] = ['running' => $running, 'autostart' => $autostart, 'agent' => $agent, 'disks' => $disks, 'passthrough' => 0,
            'xml' => "<domain><name>$name</name>" . ($nvram === '' ? '' : "<os><nvram format='raw'>$nvram</nvram></os>") . '</domain>'];
    }

    public function defined(): array
    {
        return $this->names;
    }

    public function define(string $xmlFile): void
    {
        $xml = (string) file_get_contents($xmlFile);
        $name = preg_match('#<name>([^<]+)</name>#', $xml, $m) === 1 ? $m[1] : basename($xmlFile, '.xml');
        $this->calls[] = "define $name";
        $this->names[] = $name;
        $this->machines[$name] ??= ['running' => false, 'autostart' => false, 'agent' => true, 'disks' => [], 'passthrough' => 0, 'xml' => $xml];
    }

    public function running(string $name): bool
    {
        return $this->machines[$name]['running'] ?? false;
    }

    public function xml(string $name): string
    {
        return $this->machines[$name]['xml'];
    }

    public function autostarts(string $name): bool
    {
        return $this->machines[$name]['autostart'];
    }

    public function disks(string $name): array
    {
        $disks = [];
        foreach ($this->machines[$name]['disks'] as $target => $source) {
            $disks[] = ['target' => (string) $target, 'source' => $source, 'file' => true];
        }
        for ($i = 0; $i < $this->machines[$name]['passthrough']; $i++) {
            $disks[] = ['target' => "sd$i", 'source' => "/dev/disk/by-id/fake$i", 'file' => false];
        }
        return $disks;
    }

    public function chain(string $file): array
    {
        $chain = [$file];
        while (isset($this->backing[end($chain)])) {
            $chain[] = $this->backing[end($chain)];
        }
        return $chain;
    }

    public function agent(string $name): bool
    {
        return $this->machines[$name]['agent'];
    }

    public function snapshot(string $name, array $overlays, bool $quiesce): void
    {
        $this->calls[] = "snapshot $name" . ($quiesce ? ' quiesced' : '');
        if ($this->failSnapshot || ($quiesce && $this->failQuiesce)) {
            throw new RuntimeException('simulated snapshot failure');
        }
        foreach ($overlays as $target => $overlay) {
            file_put_contents($overlay, '');
            $this->backing[$overlay] = $this->machines[$name]['disks'][$target];
            $this->machines[$name]['disks'][$target] = $overlay;
        }
    }

    public function merge(string $name, string $target, string $into): void
    {
        $this->calls[] = "merge $name $target";
        if ($this->failMerge) {
            throw new RuntimeException('simulated merge failure');
        }
        $overlay = $this->machines[$name]['disks'][$target];
        file_put_contents($into, (string) file_get_contents($overlay), FILE_APPEND);
        unset($this->backing[$overlay]);
        $this->machines[$name]['disks'][$target] = $into;
    }

    public function stop(string $name, int $timeoutSeconds): void
    {
        $this->calls[] = "stop $name";
        $this->machines[$name]['running'] = false;
    }

    public function start(string $name): void
    {
        $this->calls[] = "start $name";
        if ($this->failStart) {
            throw new RuntimeException('simulated start failure');
        }
        $this->machines[$name]['running'] = true;
    }

    public function setAutostart(string $name, bool $on): void
    {
        $this->calls[] = "autostart $name";
        $this->machines[$name]['autostart'] = $on;
    }
}
