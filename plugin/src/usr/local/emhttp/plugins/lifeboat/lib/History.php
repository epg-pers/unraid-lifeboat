<?php

declare(strict_types=1);

namespace Lifeboat;

/**
 * A short record of past runs, kept on the flash drive.
 */
final class History
{
    private const KEEP = 60;

    public function __construct(private readonly Paths $paths)
    {
    }

    /**
     * @return list<array<string,mixed>> newest first
     */
    public function all(): array
    {
        return array_values(Files::readJson($this->paths->historyFile()) ?? []);
    }

    /**
     * @param array<string,mixed> $run
     */
    public function add(array $run): void
    {
        $runs = $this->all();
        array_unshift($runs, $run);
        Files::writeJson($this->paths->historyFile(), array_slice($runs, 0, self::KEEP));
    }

    /**
     * Rewrites the stored runs, for when what a past backup holds has been changed.
     *
     * @param callable(list<array<string,mixed>>):list<array<string,mixed>> $change
     */
    public function change(callable $change): void
    {
        Files::writeJson($this->paths->historyFile(), array_slice($change($this->all()), 0, self::KEEP));
    }

    /**
     * @return array<string,mixed>|null
     */
    public function lastSuccessfulBackup(): ?array
    {
        foreach ($this->all() as $run) {
            if (($run['type'] ?? '') === 'backup' && in_array($run['status'] ?? '', ['success', 'warning'], true)) {
                return $run;
            }
        }
        return null;
    }
}
