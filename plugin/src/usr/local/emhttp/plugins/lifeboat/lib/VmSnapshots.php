<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\VmHost;
use RuntimeException;
use Throwable;

/**
 * Makes a virtual machine's disks safe to copy while it keeps running.
 *
 * A running machine is given a temporary overlay file per disk: new writes go
 * to the overlay, so the disk image underneath stops changing and can be
 * copied. Afterwards the overlay is merged back and deleted. The machine never
 * stops, and the copy is what the disk held at the moment of the snapshot.
 */
final class VmSnapshots
{
    public const SUFFIX = '.lifeboat-snapshot';
    /** The overlay grows beside the disk while the backup runs; a full disk would pause the machine. */
    private const MIN_FREE_BYTES = 1024 ** 3;
    /** A merge that keeps failing is reported again once a day (the recovery pass runs every five minutes). */
    private const REMIND_EVERY = 288;

    /** @var callable(string):void */
    private $log;

    /**
     * @param callable(string):void $log
     */
    public function __construct(private readonly VmHost $vms, private readonly Journal $journal, callable $log)
    {
        $this->log = $log;
    }

    /**
     * Prepares a machine for copying.
     *
     * @return array{paths:list<string>,xml:string,wasRunning:bool,autostart:bool,disks:array<string,string>,frozen:array<string,array{overlay:string,base:string}>,notes:list<string>,info:list<string>}
     *         notes are problems; info is worth showing but is not a problem
     */
    public function freeze(string $name): array
    {
        if (!in_array($name, $this->vms->defined(), true)) {
            throw new RuntimeException('This virtual machine no longer exists.');
        }
        $notes = [];
        $info = [];
        $running = $this->vms->running($name);
        if ($running) {
            // A snapshot left in use by an interrupted backup is merged first.
            $notes = array_merge($notes, $this->thaw($name, $this->leftovers($name)));
        }
        $disks = $this->vms->disks($name);
        $files = array_values(array_filter($disks, static fn (array $d): bool => $d['file']));
        if (count($files) < count($disks)) {
            $info[] = 'Physical disks passed through to this machine are not backed up.';
        }
        if ($files === []) {
            throw new RuntimeException('This virtual machine has no virtual disk files to back up.');
        }
        foreach ($files as $disk) {
            if (str_ends_with($disk['source'], self::SUFFIX)) {
                if ($running) {
                    throw new RuntimeException('A snapshot from an earlier backup is still in use and could not be merged.');
                }
                $notes[] = 'A snapshot from an interrupted backup is still in use. It was backed up with the disk and will be merged the next time this machine is backed up while running.';
            }
        }

        // Read before the snapshot, so the saved definition names the real disks, not the overlays.
        $xml = $this->vms->xml($name);
        $original = array_column($files, 'source', 'target');
        $frozen = [];
        if ($running) {
            $overlays = [];
            foreach ($files as $disk) {
                $overlay = $disk['source'] . self::SUFFIX;
                if (file_exists($overlay)) {
                    // Ours was merged above, but another machine sharing this disk may still depend on it.
                    if ($this->inChain($overlay)) {
                        throw new RuntimeException("$overlay is in use by another virtual machine, so no snapshot can be taken.");
                    }
                    @unlink($overlay);
                }
                $free = @disk_free_space(dirname($disk['source']));
                if ($free !== false && $free < self::MIN_FREE_BYTES) {
                    throw new RuntimeException('There is less than 1 GB free next to ' . $disk['source'] . ', which is not enough room for a snapshot.');
                }
                $overlays[$disk['target']] = $overlay;
                $frozen[$disk['target']] = ['overlay' => $overlay, 'base' => $disk['source']];
            }
            // Written first: if the job dies after the snapshot, the next run knows what to merge.
            $this->journal->vmFrozen($name, $frozen);
            ($this->log)("Taking a snapshot of $name");
            try {
                $info = array_merge($info, $this->takeSnapshot($name, $overlays));
            } catch (Throwable $e) {
                $this->thaw($name, $frozen);
                throw $e;
            }
        }

        try {
            $paths = [];
            foreach ($files as $disk) {
                array_push($paths, ...$this->vms->chain($disk['source'], $disk['format']));
            }
            $nvram = self::nvram($xml);
            if ($nvram !== '' && is_file($nvram)) {
                $paths[] = $nvram;
            }
        } catch (Throwable $e) {
            $this->thaw($name, $frozen);
            throw $e;
        }
        return ['paths' => array_values(array_unique($paths)), 'xml' => $xml, 'wasRunning' => $running,
            'autostart' => $this->vms->autostarts($name), 'disks' => $original, 'frozen' => $frozen, 'notes' => $notes, 'info' => $info];
    }

    /** True when a machine that was off when its copy began is running now. */
    public function startedMeanwhile(string $name): bool
    {
        try {
            return $this->vms->running($name);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Merges overlays back into their disks and removes them.
     *
     * @param array<string,array{overlay:string,base:string}> $frozen
     * @return list<string> problems worth telling the user about
     */
    public function thaw(string $name, array $frozen): array
    {
        if ($frozen === []) {
            return [];
        }
        $problems = [];
        $pending = false;
        try {
            $current = array_column($this->vms->disks($name), 'source', 'target');
            $running = $this->vms->running($name);
        } catch (Throwable $e) {
            return ['IMPORTANT: the snapshot could not be merged back: ' . $e->getMessage()];
        }
        foreach ($frozen as $target => $disk) {
            if (($current[$target] ?? '') !== $disk['overlay']) {
                // The snapshot was never taken, or is already merged: the file is only removed once nothing depends on it.
                if (is_file($disk['overlay']) && !$this->discard($disk['overlay'])) {
                    $problems[] = "Another snapshot of this machine was taken while it was being backed up, so {$disk['overlay']} is now part of its disk and was left in place. Do not delete it.";
                }
                continue;
            }
            if (!$running) {
                $pending = true;
                $problems[] = "The machine was shut down during its backup, so it still uses a temporary snapshot file ({$disk['overlay']}). Do not delete it. It is merged automatically once the machine is running again.";
                continue;
            }
            try {
                ($this->log)("Merging the snapshot of $name");
                $this->vms->merge($name, (string) $target, $disk['base']);
                if (!$this->discard($disk['overlay'])) {
                    throw new RuntimeException('the machine still depends on the snapshot file');
                }
            } catch (Throwable $e) {
                $pending = true;
                $problems[] = "IMPORTANT: the snapshot could not be merged back ({$e->getMessage()}). The machine keeps working and still uses {$disk['overlay']}; do not delete that file. Lifeboat will try again.";
            }
        }
        if (!$pending) {
            $this->journal->vmThawed($name);
        }
        return $problems;
    }

    /**
     * Finishes what an interrupted backup left behind. Only call while holding the job lock.
     *
     * @return list<string> one line per outcome worth telling the user about
     */
    public function recover(): array
    {
        $report = [];
        $defined = $this->vms->defined();
        foreach ($this->journal->frozenVms() as $name => $frozen) {
            $name = (string) $name;
            if (!in_array($name, $defined, true)) {
                // Deleted meanwhile. An unreadable list also looks like this, so the overlay decides.
                if (array_filter($frozen, static fn (array $d): bool => is_file($d['overlay'])) === []) {
                    $this->journal->vmThawed($name);
                }
                continue;
            }
            if (!$this->vms->running($name)) {
                continue; // nothing can be merged until it runs again
            }
            $problems = $this->thaw($name, $frozen);
            if ($problems === []) {
                $report[] = "The snapshot of $name left by an interrupted backup was merged.";
            } elseif ($this->journal->vmRetried($name) % self::REMIND_EVERY === 1) {
                $report[] = "$name: " . implode(' ', $problems); // said now and once a day, retried quietly in between
            }
        }
        return $report;
    }

    /**
     * Deletes an overlay, but only when no machine's disk depends on it.
     */
    private function discard(string $overlay): bool
    {
        if ($this->inChain($overlay)) {
            return false;
        }
        @unlink($overlay);
        return true;
    }

    /**
     * True when any machine's disk is this file or depends on it. Anything that cannot be read counts as in use.
     */
    private function inChain(string $file): bool
    {
        try {
            foreach ($this->vms->defined() as $machine) {
                foreach ($this->vms->disks($machine) as $disk) {
                    if ($disk['source'] === $file || ($disk['file'] && in_array($file, $this->vms->chain($disk['source'], $disk['format']), true))) {
                        return true;
                    }
                }
            }
            return false;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * The path of the machine's UEFI settings file, or '' when it has none.
     */
    public static function nvram(string $xml): string
    {
        if (preg_match('#<nvram\b[^>]*>([^<]+)</nvram>#', $xml, $m) !== 1) {
            return '';
        }
        return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1));
    }

    /**
     * Overlays of ours that the machine is using without a journal entry, as after a reboot mid-backup.
     *
     * @return array<string,array{overlay:string,base:string}>
     */
    private function leftovers(string $name): array
    {
        $found = [];
        foreach ($this->vms->disks($name) as $disk) {
            if (!$disk['file'] || !str_ends_with($disk['source'], self::SUFFIX)) {
                continue;
            }
            $chain = $this->vms->chain($disk['source'], $disk['format']);
            if (isset($chain[1])) {
                $found[$disk['target']] = ['overlay' => $disk['source'], 'base' => $chain[1]];
            }
        }
        return $found;
    }

    /**
     * @param array<string,string> $overlays
     * @return list<string> notes
     */
    private function takeSnapshot(string $name, array $overlays): array
    {
        if (!$this->vms->agent($name)) {
            $this->vms->snapshot($name, $overlays, false);
            return ['The guest agent is not installed in this machine, so the copy is like the disk after a power cut: usable, but programs inside may need to recover.'];
        }
        try {
            $this->vms->snapshot($name, $overlays, true);
            return [];
        } catch (Throwable $e) {
            ($this->log)("$name: could not pause its filesystems ({$e->getMessage()}); taking the snapshot without");
            $this->vms->snapshot($name, $overlays, false);
            return ['Its filesystems could not be paused for the snapshot, so the copy is like the disk after a power cut.'];
        }
    }
}
