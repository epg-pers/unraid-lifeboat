<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\Notifier;
use Throwable;

/**
 * Keeps backups trustworthy: a weekly integrity check, a monthly test restore,
 * and a warning when backups have stopped happening.
 */
final class Maintenance
{
    private const WEEK = 7 * 86400;
    private const MONTH = 30 * 86400;
    private const TEST_RESTORE_LIMIT = 512 * 1024 * 1024;

    public function __construct(
        private readonly Paths $paths,
        private readonly Destinations $destinations,
        private readonly History $history,
        private readonly Notifier $notifier,
    ) {
    }

    /**
     * Runs whichever checks are due. Called after each scheduled backup.
     *
     * @param array<string,mixed> $config
     * @return list<string> one line per check that ran
     */
    public function runDue(array $config, JobState $state, int $now): array
    {
        $record = Files::readJson($this->paths->maintenanceFile()) ?? [];
        $report = [];
        if (!empty($config['verify']['checkWeekly']) && $now - (int) ($record['lastCheck'] ?? 0) >= self::WEEK) {
            $state->step('Checking backup integrity');
            $problems = $this->check($config);
            if (is_file($this->paths->cancelFile())) {
                return $report; // cancelled part way: nothing was learned, so nothing is recorded
            }
            $record['lastCheck'] = $now;
            $record['lastCheckOk'] = $problems === [];
            $report[] = $problems === [] ? 'Integrity check passed.' : 'Integrity check FAILED: ' . implode('; ', $problems);
            if ($problems !== []) {
                $this->notifier->notify('alert', 'Backup integrity check failed', implode('; ', $problems));
            }
        }
        if (!empty($config['verify']['testRestoreMonthly']) && $now - (int) ($record['lastTestRestore'] ?? 0) >= self::MONTH) {
            $state->step('Test-restoring one item');
            $result = $this->testRestore($config, (int) ($record['testRestoreCount'] ?? 0));
            if (is_file($this->paths->cancelFile())) {
                return $report;
            }
            $record['lastTestRestore'] = $now;
            $record['testRestoreCount'] = (int) ($record['testRestoreCount'] ?? 0) + 1;
            $record['lastTestRestoreOk'] = $result['ok'];
            $record['lastTestRestoreItem'] = $result['item'];
            $report[] = $result['message'];
            if (!$result['ok']) {
                $this->notifier->notify('alert', 'Test restore failed', $result['message']);
            }
        }
        if ($report !== []) {
            Files::writeJson($this->paths->maintenanceFile(), $record);
            foreach ($report as $line) {
                $state->log($line);
            }
        }
        return $report;
    }

    /**
     * @param array<string,mixed> $config
     * @return list<string> problems found
     */
    public function check(array $config): array
    {
        $problems = [];
        foreach ($config['destinations'] as $dest) {
            if (empty($dest['enabled'])) {
                continue;
            }
            try {
                $this->destinations->restic($dest, (string) $config['password'])->check();
            } catch (Throwable $e) {
                $problems[] = $dest['name'] . ': ' . $e->getMessage();
            }
        }
        return $problems;
    }

    /**
     * Restores the newest backup of one item into a scratch folder and verifies every file.
     *
     * @param array<string,mixed> $config
     * @return array{ok:bool,item:string,message:string}
     */
    public function testRestore(array $config, int $rotation): array
    {
        $target = $this->paths->scratchDir . '/test-restore';
        Files::removeTree($target);
        try {
            foreach ($config['destinations'] as $dest) {
                if (empty($dest['enabled'])) {
                    continue;
                }
                $restic = $this->destinations->restic($dest, (string) $config['password']);
                $latest = [];
                foreach ($restic->snapshots([Restic::TAG]) as $snap) {
                    foreach ($snap['tags'] as $tag) {
                        // A saved image is one large file: reading it back proves little and takes a data item's turn.
                        if (str_starts_with($tag, 'item=') && $tag !== Restic::itemTag(Manifest::ITEM_ID) && !str_starts_with($tag, 'item=image:')) {
                            $latest[substr($tag, 5)] = $snap;
                        }
                    }
                }
                if ($latest === []) {
                    continue;
                }
                // The scratch space is in memory, so only an item known to be small is restored into it.
                $pool = array_filter($latest, static fn (array $s): bool => $s['size'] > 0 && $s['size'] < self::TEST_RESTORE_LIMIT);
                if ($pool === []) {
                    $restic->check('2%');
                    return ['ok' => true, 'item' => '', 'message' => "Every item is too large to test-restore in memory, so a sample of the stored data at {$dest['name']} was read back and verified instead."];
                }
                ksort($pool);
                $itemId = array_keys($pool)[$rotation % count($pool)];
                $restic->restore($pool[$itemId]['id'], $target, [], true);
                return ['ok' => true, 'item' => $itemId, 'message' => "Test restore of $itemId from {$dest['name']} succeeded."];
            }
            return ['ok' => true, 'item' => '', 'message' => 'There is nothing to test-restore yet.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'item' => '', 'message' => 'Test restore failed: ' . $e->getMessage()];
        } finally {
            Files::removeTree($target);
        }
    }

    /**
     * Warns when the newest good backup is older than the configured limit.
     *
     * @param array<string,mixed> $config
     */
    public function watchdog(array $config, int $now): bool
    {
        $limit = (int) ($config['notify']['staleDays'] ?? 0);
        if (empty($config['setupComplete']) || $limit <= 0) {
            return false;
        }
        $last = $this->history->lastSuccessfulBackup();
        $age = $last === null ? null : $now - (int) $last['finished'];
        if ($age !== null && $age < $limit * 86400) {
            return false;
        }
        $message = $last === null
            ? 'Lifeboat is set up but has not completed a backup yet.'
            : 'The last good backup was ' . (int) floor($age / 86400) . ' days ago.';
        $this->notifier->notify('warning', 'Backups have stopped', $message);
        return true;
    }
}
