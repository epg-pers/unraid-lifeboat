<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ProcessRunner;
use Lifeboat\System\Runner;

/**
 * How big the folders offered for backup are, so that a large one can be left out.
 *
 * Measuring a folder means reading every entry in it, which can take minutes on a full
 * share. So the web page only asks; a background worker measures, at low priority, and
 * the answers are remembered for a day.
 */
final class FolderSizes
{
    /** Seconds an answer is good for. */
    public const FRESH = 86400;
    /** Seconds after which a folder still waiting is asked for again: its worker has probably died. */
    public const WAITING = 900;
    /** Seconds to spend on one folder before giving up on it. */
    public const TIMEOUT = 300;
    /** Folders one request may ask about. */
    public const MOST = 200;

    public function __construct(private readonly Paths $paths, private readonly Runner $runner)
    {
    }

    /**
     * What is known about each folder, marking the ones that need measuring as waiting.
     *
     * @param list<string> $folders
     * @return array{sizes:array<string,array{state:string,bytes:int|null}>,queued:bool} queued: a worker needs to be started
     */
    public function ask(array $folders, int $now): array
    {
        $queued = false;
        $sizes = [];
        $this->change(function (array $all) use ($folders, $now, &$queued, &$sizes): array {
            foreach ($folders as $folder) {
                $entry = $all[$folder] ?? null;
                $age = $entry === null ? PHP_INT_MAX : $now - $entry['at'];
                if ($entry === null || $age < 0 || $age > ($entry['state'] === 'waiting' ? self::WAITING : self::FRESH)) {
                    // The last figure is kept on show while a newer one is worked out.
                    $entry = ['state' => 'waiting', 'bytes' => $entry['bytes'] ?? null, 'at' => $now];
                    $all[$folder] = $entry;
                    $queued = true;
                }
                $sizes[$folder] = ['state' => $entry['state'], 'bytes' => $entry['bytes']];
            }
            // Folders nobody has asked about for a week are forgotten.
            return array_filter($all, static fn (array $e): bool => $now - $e['at'] < 7 * self::FRESH);
        });
        return ['sizes' => $sizes, 'queued' => $queued];
    }

    /**
     * Which of these folders have never been asked about.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    public function unknown(array $folders): array
    {
        $all = $this->all();
        return array_values(array_filter($folders, static fn (string $f): bool => !isset($all[$f])));
    }

    /**
     * Measures every folder that is waiting, one at a time. Run by the background worker.
     */
    public function measureWaiting(): void
    {
        Files::ensureDir($this->paths->stateDir);
        $tried = [];
        do {
            // One at a time: two would only compete for the same disks. A second worker leaves
            // at once, because the first one picks up whatever is added while it runs.
            $lock = fopen($this->paths->stateDir . '/sizes.worker.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                return;
            }
            try {
                while (($next = $this->nextWaiting($tried)) !== null) {
                    $tried[$next] = true;
                    $result = $this->measure($next);
                    $this->change(static function (array $all) use ($next, $result): array {
                        $all[$next] = $result + ['at' => time()];
                        return $all;
                    });
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            // A folder queued in the instant between the last look and letting go would otherwise be left.
        } while ($this->leftWaiting($tried));
    }

    /**
     * @param array<string,true> $tried
     */
    private function leftWaiting(array $tried): bool
    {
        return array_diff_key(array_filter($this->all(), static fn (array $e): bool => $e['state'] === 'waiting'), $tried) !== [];
    }

    /**
     * @param array<string,true> $tried
     */
    private function nextWaiting(array $tried): ?string
    {
        foreach ($this->all() as $folder => $entry) {
            if ($entry['state'] === 'waiting' && !isset($tried[$folder])) {
                return (string) $folder;
            }
        }
        return null;
    }

    /**
     * @return array{state:string,bytes:int|null}
     */
    private function measure(string $folder): array
    {
        if (!file_exists($folder)) {
            return ['state' => 'missing', 'bytes' => null];
        }
        // The size of the contents, as a backup would read them; at the lowest priority for processor and disk.
        $result = $this->runner->run(['nice', '-n', '19', 'ionice', '-c', '3', 'du', '-sb', '--', $folder], [], null, null, self::TIMEOUT);
        if ($result->code === ProcessRunner::TIMED_OUT) {
            return ['state' => 'slow', 'bytes' => null];
        }
        // du still prints its total when a few entries could not be read.
        if (preg_match('/^(\d+)\s/m', $result->stdout, $match) === 1) {
            return ['state' => 'done', 'bytes' => (int) $match[1]];
        }
        return ['state' => 'failed', 'bytes' => null];
    }

    /**
     * @return array<string,array{state:string,bytes:int|null,at:int}>
     */
    private function all(): array
    {
        $all = [];
        foreach (Files::readJson($this->file()) ?? [] as $folder => $entry) {
            if (is_string($folder) && is_array($entry) && isset($entry['state'], $entry['at'])) {
                $all[$folder] = ['state' => (string) $entry['state'], 'bytes' => isset($entry['bytes']) ? (int) $entry['bytes'] : null, 'at' => (int) $entry['at']];
            }
        }
        return $all;
    }

    /**
     * Reads, changes and writes the remembered sizes as one step: the web page and the worker both do it.
     *
     * @param callable(array<string,array{state:string,bytes:int|null,at:int}>):array<string,array{state:string,bytes:int|null,at:int}> $change
     */
    private function change(callable $change): void
    {
        Files::ensureDir($this->paths->stateDir);
        $lock = fopen($this->file() . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('The folder sizes could not be saved.');
        }
        try {
            Files::writeJson($this->file(), $change($this->all()));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function file(): string
    {
        return $this->paths->stateDir . '/sizes.json';
    }
}
