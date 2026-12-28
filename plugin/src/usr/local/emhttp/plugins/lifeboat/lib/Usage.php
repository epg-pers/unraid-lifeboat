<?php

declare(strict_types=1);

namespace Lifeboat;

/**
 * How much each destination held after each backup: one small number a day, kept on the
 * flash drive, so the growth of the backups can be shown without asking the storage provider.
 */
final class Usage
{
    /** A little over a year of daily backups. */
    private const KEEP = 400;

    public function __construct(private readonly Paths $paths)
    {
    }

    /**
     * @return list<array{t:int,bytes:array<string,int>}> oldest first
     */
    public function all(): array
    {
        $points = [];
        foreach (Files::readJson($this->file()) ?? [] as $point) {
            if (is_array($point) && isset($point['t']) && is_array($point['bytes'] ?? null)) {
                $points[] = ['t' => (int) $point['t'], 'bytes' => array_map('intval', $point['bytes'])];
            }
        }
        return $points;
    }

    /**
     * @param array<string,int> $bytes destination id => bytes stored
     */
    public function record(int $now, array $bytes): void
    {
        if ($bytes === []) {
            return;
        }
        $points = $this->all();
        $last = end($points);
        if ($last !== false && date('Y-m-d', $last['t']) === date('Y-m-d', $now)) {
            // One point a day is plenty; a destination not measured this time keeps its earlier figure.
            array_pop($points);
            $bytes += $last['bytes'];
        }
        $points[] = ['t' => $now, 'bytes' => $bytes];
        Files::writeJson($this->file(), array_slice($points, -self::KEEP));
    }

    private function file(): string
    {
        return $this->paths->configDir . '/usage.json';
    }
}
