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
    /** @var array<string,array<string,string>> the disks each machine was created with */
    private array $catalog = [];
    public bool $failSnapshot = false;
    public bool $failQuiesce = false;
    public bool $failMerge = false;
    public bool $failStart = false;
    /** Simulates libvirt not answering. */
    public bool $down = false;
    /** @var array<string,string> image file => format, for images that are not raw */
    public array $formats = [];
    /** @var list<array{string,string}> every chain() call: file, format */
    public array $chainCalls = [];

    /**
     * @param array<string,string> $disks target => image file
     */
    public function add(string $name, array $disks, bool $running = true, string $nvram = '', bool $agent = true, bool $autostart = false): void
    {
        $this->names[] = $name;
        $this->catalog[$name] = $disks;
        $this->machines[$name] = ['running' => $running, 'autostart' => $autostart, 'agent' => $agent, 'disks' => $disks, 'passthrough' => 0,
            'xml' => "<domain><name>$name</name>" . ($nvram === '' ? '' : "<os><nvram format='raw'>$nvram</nvram></os>") . '</domain>'];
    }

    public function defined(): array
    {
        if ($this->down) {
            throw new RuntimeException('libvirt is not answering');
        }
        return $this->names;
    }

    public function define(string $xmlFile): void
    {
        $xml = (string) file_get_contents($xmlFile);
        $name = preg_match('#<name>([^<]+)</name>#', $xml, $m) === 1 ? $m[1] : basename($xmlFile, '.xml');
        $this->calls[] = "define $name";
        $this->names[] = $name;
        // A real definition names its disks; here they are remembered from when the machine was first made.
        $this->machines[$name] ??= ['running' => false, 'autostart' => false, 'agent' => true, 'disks' => $this->catalog[$name] ?? [], 'passthrough' => 0, 'xml' => $xml];
    }

    public function running(string $name): bool
    {
        if ($this->down || !isset($this->machines[$name])) {
            throw new RuntimeException('libvirt is not answering');
        }
        return $this->machines[$name]['running'];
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
            $disks[] = ['target' => (string) $target, 'source' => $source, 'file' => true,
                'format' => isset($this->backing[$source]) ? 'qcow2' : ($this->formats[$source] ?? 'raw')];
        }
        for ($i = 0; $i < $this->machines[$name]['passthrough']; $i++) {
            $disks[] = ['target' => "sd$i", 'source' => "/dev/disk/by-id/fake$i", 'file' => false, 'format' => 'raw'];
        }
        return $disks;
    }

    public function chain(string $file, string $format): array
    {
        $this->chainCalls[] = [$file, $format];
        if (!is_file($file)) {
            throw new RuntimeException("Could not read the virtual disk $file.");
        }
        $chain = [$file];
        if ($format === 'raw') {
            return $chain; // a raw image depends on nothing, whatever its contents claim
        }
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
        if (($this->backing[$overlay] ?? null) !== $into) {
            throw new RuntimeException("$into is not the image directly under $overlay");
        }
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
