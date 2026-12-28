<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ContainerHost;
use Throwable;

/**
 * Remembers what a job has changed and not yet put back: containers it stopped
 * and data it moved aside. If the job is killed, the next run reads the journal
 * and undoes those changes.
 *
 * The journal lives in memory-backed storage on purpose. After a reboot Unraid
 * starts containers itself, and a path moved aside is found by its name.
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
     * @param array<string,string> $moved   original path => where it was moved to
     * @param list<string>         $created paths that did not exist before the restore
     */
    public function restoring(string $container, bool $wasRunning, array $moved, array $created): void
    {
        $data = $this->read();
        $data['restores'][$container] = ['wasRunning' => $wasRunning, 'moved' => $moved, 'created' => $created];
        $this->write($data);
    }

    public function restored(string $container): void
    {
        $data = $this->read();
        unset($data['restores'][$container]);
        $this->write($data);
    }

    public function isEmpty(): bool
    {
        $data = $this->read();
        return $data['stopped'] === [] && $data['restores'] === [];
    }

    /**
     * Undoes whatever an interrupted job left behind.
     * Only call while holding the job lock.
     *
     * @return list<string> one line per action, for the notification
     */
    public function recover(ContainerHost $containers): array
    {
        $data = $this->read();
        $report = [];
        foreach ($data['restores'] as $name => $entry) {
            $failures = self::rollback((array) $entry['moved'], array_values((array) $entry['created']));
            $report[] = $failures === []
                ? "The restore of $name was interrupted; its previous data was put back."
                : "The restore of $name was interrupted and could not be fully undone: " . implode(' ', $failures);
            if (!empty($entry['wasRunning'])) {
                $data['stopped'][$name] = time();
            }
        }
        foreach (array_keys($data['stopped']) as $name) {
            try {
                $containers->start((string) $name);
                $report[] = "$name was left stopped by an interrupted job and has been started.";
            } catch (Throwable $e) {
                $report[] = "$name was left stopped by an interrupted job and could not be started: " . $e->getMessage();
            }
        }
        @unlink($this->file());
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
     * @return array{stopped:array<string,int>,restores:array<string,array<string,mixed>>}
     */
    private function read(): array
    {
        $data = Files::readJson($this->file()) ?? [];
        return ['stopped' => (array) ($data['stopped'] ?? []), 'restores' => (array) ($data['restores'] ?? [])];
    }

    /**
     * @param array{stopped:array<string,int>,restores:array<string,array<string,mixed>>} $data
     */
    private function write(array $data): void
    {
        if ($data['stopped'] === [] && $data['restores'] === []) {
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
