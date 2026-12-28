<?php

declare(strict_types=1);

namespace Lifeboat;

use Throwable;

/**
 * Removes one folder of one item from every backup made so far, and frees the space.
 *
 * For someone who backed up a folder they did not need: unticking it stops future
 * backups from including it, and this takes it out of the existing ones.
 *
 * Each backup is changed in an order that is safe to interrupt: the copy without the
 * folder is written first, then an index that points at it, and only then are the old
 * copy and the old index removed. Stopped half way, the backup is still restorable
 * and running the removal again finishes the work.
 */
final class PurgeJob
{
    /** @var callable():bool */
    private $cancelled;

    /**
     * @param callable():bool $cancelled
     */
    public function __construct(
        private readonly Destinations $destinations,
        private readonly History $history,
        private readonly JobState $state,
        callable $cancelled,
        private readonly string $mountRoot = '/mnt',
    ) {
        $this->cancelled = $cancelled;
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed> the run, as kept in the history
     */
    public function run(array $config, string $id, string $itemId, string $folder): array
    {
        $started = time();
        $changed = 0;
        $notes = [];
        $failed = [];
        foreach ($config['destinations'] as $destination) {
            if (($this->cancelled)()) {
                break;
            }
            try {
                $restic = $this->destinations->restic($destination, (string) $config['password']);
                $changed += $this->purge($restic, (string) $destination['id'], (string) $destination['name'], $itemId, $folder, $notes);
            } catch (Throwable $e) {
                $failed[] = "{$destination['name']}: {$e->getMessage()}";
                $this->state->log("{$destination['name']}: {$e->getMessage()}");
            }
        }

        $name = substr($itemId, (int) strpos($itemId, ':') + 1);
        if (($this->cancelled)()) {
            $status = 'cancelled';
            $message = "Cancelled. $folder was removed from " . self::backups($changed) . '; run it again to finish.';
        } elseif ($failed !== []) {
            $status = $changed > 0 ? 'warning' : 'failed';
            $message = "$folder was removed from " . self::backups($changed) . ', but not everywhere. ' . implode(' ', $failed);
        } else {
            $status = $notes === [] ? 'success' : 'warning';
            $message = $changed === 0 && $notes === [] ? "No backup holds $folder." : "$folder was removed from " . self::backups($changed) . '.';
        }
        $message = trim($message . ' ' . implode(' ', array_unique($notes)));
        return ['id' => $id, 'type' => 'purge', 'trigger' => 'manual', 'started' => $started, 'finished' => time(), 'status' => $status, 'message' => $message,
            'items' => [['id' => $itemId, 'name' => $name, 'status' => $status === 'cancelled' ? 'warning' : $status, 'message' => $message]]];
    }

    /**
     * @param list<string> $notes
     * @return int how many backups were changed
     */
    private function purge(Restic $restic, string $destId, string $destName, string $itemId, string $folder, array &$notes): int
    {
        $this->state->step("Reading the backups in $destName");
        $restic->unlock();
        $have = array_column($restic->snapshots([Restic::TAG, Restic::itemTag($itemId)]), 'id', 'id');
        $indexes = $restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)]);
        $entries = [];
        $finished = [];
        foreach ($indexes as $n => $index) {
            if (($this->cancelled)()) {
                return 0;
            }
            $this->state->step('Reading backup ' . ($n + 1) . ' of ' . count($indexes) . " in $destName", $n + 1, count($indexes));
            $doc = json_decode($restic->dump($index['id'], '/' . Manifest::FILENAME), true);
            $at = null;
            foreach (is_array($doc) ? ($doc['items'] ?? []) : [] as $k => $item) {
                if (($item['id'] ?? '') === $itemId) {
                    $at = $k;
                }
            }
            $run = self::runOf($index);
            if ($run === '' || $at === null) {
                continue;
            }
            if (in_array($folder, (array) ($doc['items'][$at]['paths'] ?? []), true)) {
                $entries[] = ['index' => $index, 'run' => $run, 'doc' => $doc, 'at' => $at];
            } else {
                $finished[$run] = true;
            }
        }

        $changed = 0;
        foreach ($entries as $n => $entry) {
            if (($this->cancelled)()) {
                break;
            }
            ['index' => $index, 'run' => $run, 'doc' => $doc, 'at' => $at] = $entry;
            $this->state->step('Removing it from backup ' . ($n + 1) . ' of ' . count($entries) . " in $destName", $n + 1, count($entries));
            $this->state->progress(['percent' => $n / count($entries) * 100, 'bytesDone' => 0, 'bytesTotal' => 0]);
            $old = (string) $doc['items'][$at]['snapshot'];
            if (isset($finished[$run])) {
                // Left by a removal that was interrupted: an index without the folder already took this one's place.
                if (isset($have[$old])) {
                    $restic->forgetSnapshots([$old]);
                }
                $restic->forgetSnapshots([$index['id']]);
                $changed++;
                continue;
            }
            if (!isset($have[$old])) {
                $notes[] = 'The backup from ' . substr($index['time'], 0, 10) . ' no longer has a copy of this item, so there was nothing to remove from it.';
                continue;
            }
            $remaining = array_values(array_diff((array) $doc['items'][$at]['paths'], [$folder]));
            if ($remaining === []) {
                $notes[] = 'In the backup from ' . substr($index['time'], 0, 10) . ' it is the only folder saved for this item, so that backup was left as it is.';
                continue;
            }

            $new = $restic->rewriteWithout($old, $folder);
            $doc['items'][$at]['paths'] = $remaining;
            $doc['items'][$at]['snapshot'] = $new === '' ? $old : $new;
            $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            Manifest::parse($json, $this->mountRoot); // never store an index a restore could not read
            $saved = $restic->backupDocument(substr($run, 4), Manifest::ITEM_ID, Manifest::FILENAME, $json, $index['time']);
            if ($restic->dump($saved['snapshot'], '/' . Manifest::FILENAME) !== $json) {
                throw new \RuntimeException('the new index could not be read back, so nothing was removed from this backup');
            }
            if ($new !== '') {
                $restic->forgetSnapshots([$old]);
            }
            $restic->forgetSnapshots([$index['id']]);
            $this->state->log('Removed from the backup of ' . substr($index['time'], 0, 16));
            $this->remember(substr($run, 4), $destId, $itemId, $folder, $old, $doc['items'][$at]['snapshot'], $index['id'], $saved['snapshot'],
                $new === '' ? null : $restic->restoreSize($new));
            $changed++;
        }
        if ($changed > 0 && !($this->cancelled)()) {
            $this->state->step("Freeing the space in $destName");
            $restic->prune();
        }
        return $changed;
    }

    /**
     * Keeps this server's own record of the backup in step with what is stored.
     */
    private function remember(string $runId, string $destId, string $itemId, string $folder, string $old, string $new, string $oldIndex, string $newIndex, ?int $size): void
    {
        $this->history->change(static function (array $runs) use ($runId, $destId, $itemId, $folder, $old, $new, $oldIndex, $newIndex, $size): array {
            foreach ($runs as &$run) {
                if (($run['id'] ?? '') !== $runId || !is_array($run['items'] ?? null)) {
                    continue;
                }
                foreach ($run['items'] as &$item) {
                    if (($item['id'] ?? '') === $itemId && ($item['snapshots'][$destId] ?? '') === $old) {
                        $item['snapshots'][$destId] = $new;
                        $item['paths'] = array_values(array_diff((array) ($item['paths'] ?? []), [$folder]));
                        if ($size !== null) {
                            $item['bytesTotal'] = $size;
                        }
                    }
                }
                unset($item);
                if (($run['destinations'][$destId]['manifest'] ?? '') === $oldIndex) {
                    $run['destinations'][$destId]['manifest'] = $newIndex;
                }
            }
            unset($run);
            return $runs;
        });
    }

    /**
     * @param array{tags:list<string>} $snapshot
     */
    private static function runOf(array $snapshot): string
    {
        foreach ($snapshot['tags'] as $tag) {
            if (str_starts_with($tag, 'run=')) {
                return $tag;
            }
        }
        return '';
    }

    private static function backups(int $n): string
    {
        return $n === 1 ? '1 backup' : "$n backups";
    }
}
