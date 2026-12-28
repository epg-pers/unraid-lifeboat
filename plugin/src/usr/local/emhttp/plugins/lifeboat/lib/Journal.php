<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ContainerHost;
use Lifeboat\System\VmHost;
use Throwable;

/**
 * Remembers what a job has changed and not yet put back: containers it stopped,
 * data it moved aside and virtual machines running on a temporary snapshot.
 * If the job is killed, the next run reads the journal and undoes those changes.
 *
 * The journal lives in memory-backed storage on purpose. After a reboot Unraid
 * starts containers itself, a path moved aside is found by its name, and a
 * snapshot left in use is merged by the next backup of that machine.
 */
final class Journal
{
    public function __construct(private readonly Paths $paths)
    {
    }

    public function stopped(string $container): void
    {
        $data = $this->read();
        $data['stopped'][$container] = time();
        $this->write($data);
    }

    public function started(string $container): void
    {
        $data = $this->read();
        unset($data['stopped'][$container]);
        $this->write($data);
    }

    /**
     * Records a restore in progress. Call again as more is moved or created.
     *
     * @param string               $key     a container name, or an item id such as "vm:name" or "folder:id"
     * @param array<string,string> $moved   original path => where it was moved to
     * @param list<string>         $created paths that did not exist before the restore
     */
    public function restoring(string $key, bool $wasRunning, array $moved, array $created): void
    {
        $data = $this->read();
        $data['restores'][$key] = ['wasRunning' => $wasRunning, 'moved' => $moved, 'created' => $created];
        $this->write($data);
    }

    public function restored(string $key): void
    {
        $data = $this->read();
        unset($data['restores'][$key]);
        $this->write($data);
    }

    /**
     * Records that a virtual machine is about to run on temporary snapshot files.
     *
     * @param array<string,array{overlay:string,base:string}> $disks by disk target
     */
    public function vmFrozen(string $vm, array $disks): void
    {
        $data = $this->read();
        $data['vms'][$vm] = $disks;
        $this->write($data);
    }

    public function vmThawed(string $vm): void
    {
        $data = $this->read();
        unset($data['vms'][$vm], $data['tries']['vm:' . $vm]);
        $this->write($data);
    }

    /**
     * Counts another failed attempt to merge a machine's snapshot.
     */
    public function vmRetried(string $vm): int
    {
        $data = $this->read();
        $data['tries']['vm:' . $vm] = (int) ($data['tries']['vm:' . $vm] ?? 0) + 1;
        $this->write($data);
        return $data['tries']['vm:' . $vm];
    }

    /**
     * @return array<string,array<string,array{overlay:string,base:string}>>
     */
    public function frozenVms(): array
    {
        return $this->read()['vms'];
    }

    public function isEmpty(): bool
    {
        $data = $this->read();
        return $data['stopped'] === [] && $data['restores'] === [] && $data['vms'] === [];
    }

    /** How many passes keep trying before giving up on a container that will not start. */
    private const MAX_TRIES = 12;

    /**
     * Undoes whatever an interrupted job left behind.
     * Only call while holding the job lock.
     *
     * Anything that cannot be undone yet (the array is not mounted, Docker is
     * down) stays in the journal for the next pass.
     *
     * @return list<string> one line per outcome worth telling the user about
     */
    public function recover(ContainerHost $containers, ?VmHost $vms = null): array
    {
        $data = $this->read();
        $report = [];
        foreach ($data['restores'] as $name => $entry) {
            $name = (string) $name;
            $moved = (array) $entry['moved'];
            $reachable = true;
            foreach (array_keys($moved) as $path) {
                $reachable = $reachable && is_dir(dirname((string) $path));
            }
            if (!$reachable) {
                continue; // the disk is not mounted: try again later rather than claim success
            }
            $failures = self::rollback($moved, array_values((array) $entry['created']));
            $label = (string) preg_replace('/^(vm|folder):/', '', $name);
            $report[] = $failures === []
                ? "The restore of $label was interrupted; its previous data was put back."
                : "The restore of $label was interrupted and could not be fully undone: " . implode(' ', $failures);
            unset($data['restores'][$name]);
            if (empty($entry['wasRunning'])) {
                continue;
            }
            if (!str_starts_with($name, 'vm:')) {
                $data['stopped'][$name] = $data['stopped'][$name] ?? time();
                continue;
            }
            try {
                $vms?->start($label);
                $report[] = "The virtual machine $label was started again.";
            } catch (Throwable $e) {
                $report[] = "The virtual machine $label could not be started again: " . $e->getMessage();
            }
        }
        $tries = (array) ($data['tries'] ?? []);
        foreach (array_keys($data['stopped']) as $name) {
            if (isset($data['restores'][$name])) {
                continue; // its data is not back yet
            }
            try {
                $containers->start((string) $name);
                $report[] = "$name was left stopped by an interrupted job and has been started.";
                unset($data['stopped'][$name], $tries[$name]);
            } catch (Throwable $e) {
                $tries[$name] = (int) ($tries[$name] ?? 0) + 1;
                if ($tries[$name] >= self::MAX_TRIES) {
                    $report[] = "$name was left stopped by an interrupted job and could not be started: " . $e->getMessage();
                    unset($data['stopped'][$name], $tries[$name]);
                }
            }
        }
        $data['tries'] = $tries;
        $this->write($data);
        return $report;
    }

    /**
     * Puts moved-aside data back, newest move first, and removes what the restore created.
     *
     * @param array<string,string> $moved
     * @param list<string>         $created
     * @return list<string> what could not be undone, in plain words
     */
    public static function rollback(array $moved, array $created): array
    {
        $failures = [];
        foreach ($created as $path) {
            Files::removeTree($path);
        }
        foreach (array_reverse($moved, true) as $path => $aside) {
            if (!file_exists($aside)) {
                continue;
            }
            Files::removeTree((string) $path);
            if (file_exists((string) $path) || !@rename($aside, (string) $path)) {
                $failures[] = "The previous contents of $path are in $aside.";
            }
        }
        return $failures;
    }

    /**
     * @return array{stopped:array<string,int>,restores:array<string,array<string,mixed>>,tries:array<string,int>,vms:array<string,array<string,array{overlay:string,base:string}>>}
     */
    private function read(): array
    {
        $data = Files::readJson($this->file()) ?? [];
        return ['stopped' => (array) ($data['stopped'] ?? []), 'restores' => (array) ($data['restores'] ?? []),
            'tries' => (array) ($data['tries'] ?? []), 'vms' => (array) ($data['vms'] ?? [])];
    }

    /**
     * @param array{stopped:array<string,int>,restores:array<string,array<string,mixed>>,tries?:array<string,int>,vms:array<string,mixed>} $data
     */
    private function write(array $data): void
    {
        if ($data['stopped'] === [] && $data['restores'] === [] && $data['vms'] === []) {
            @unlink($this->file());
            return;
        }
        Files::writeJson($this->file(), $data);
    }

    private function file(): string
    {
        return $this->paths->stateDir . '/journal.json';
    }
}
