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
 * folder is written first, then an index that points at it; only then is the old index
 * removed, and last of all the old copy. At every point each index points at a copy
 * that exists, and running the removal again finishes the work.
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
        if (Config::itemType($itemId) !== 'container') {
            throw new \InvalidArgumentException('Only a folder of a container can be removed from existing backups.');
        }
        $started = time();
        $changed = 0;
        $notes = [];
        $failed = [];
        $skipped = [];
        $sizes = [];
        foreach ($config['destinations'] as $destination) {
            if (($this->cancelled)()) {
                break;
            }
            try {
                $restic = $this->destinations->restic($destination, (string) $config['password']);
                $this->purge($restic, (string) $destination['id'], (string) $destination['name'], $itemId, $folder, $notes, $changed, $skipped, $sizes);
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
            $message = "$folder was removed from " . self::backups($changed) . ', but not everywhere; run it again to finish. ' . implode(' ', $failed);
        } else {
            $status = $notes === [] ? 'success' : 'warning';
            $message = $changed === 0 && $notes === [] ? "No backup holds $folder." : "$folder was removed from " . self::backups($changed) . '.';
            // Only now is it true everywhere, so only now does this server's record of each backup stop listing the folder.
            $this->history->change(static fn (array $runs): array => self::afterRemoval($runs, $itemId, $folder, $skipped, $sizes));
        }
        $message = trim($message . ' ' . implode(' ', array_unique($notes)));
        return ['id' => $id, 'type' => 'purge', 'trigger' => 'manual', 'started' => $started, 'finished' => time(), 'status' => $status, 'message' => $message,
            'items' => [['id' => $itemId, 'name' => $name, 'status' => $status === 'cancelled' ? 'warning' : $status, 'message' => $message]]];
    }

    /**
     * The history once the folder is gone everywhere: no backup lists it, and none counts it.
     *
     * @param list<array<string,mixed>> $runs
     * @param array<string,true>        $skipped ids of runs that still hold the folder on purpose
     * @param array<string,int>         $sizes   run id => size of the item now, for the runs measured
     * @return list<array<string,mixed>>
     */
    public static function afterRemoval(array $runs, string $itemId, string $folder, array $skipped, array $sizes): array
    {
        // A run that is no longer in storage, or was changed by a removal that broke off, was not
        // measured. It is taken to be no larger than the largest one known to be without the folder.
        $known = array_values($sizes);
        foreach ($runs as $run) {
            foreach (($run['type'] ?? '') === 'backup' && is_array($run['items'] ?? null) ? $run['items'] : [] as $item) {
                if (($item['id'] ?? '') === $itemId && ($item['status'] ?? '') !== 'failed' && is_array($item['paths'] ?? null) && !in_array($folder, $item['paths'], true)) {
                    $known[] = (int) ($item['bytesTotal'] ?? 0);
                }
            }
        }
        $largest = $known === [] ? null : max($known);
        foreach ($runs as &$run) {
            $runId = (string) ($run['id'] ?? '');
            if (($run['type'] ?? '') !== 'backup' || isset($skipped[$runId]) || !is_array($run['items'] ?? null)) {
                continue;
            }
            foreach ($run['items'] as &$item) {
                if (($item['id'] ?? '') === $itemId && is_array($item['paths'] ?? null) && in_array($folder, $item['paths'], true)) {
                    $item['paths'] = array_values(array_diff($item['paths'], [$folder]));
                    $item['bytesTotal'] = $sizes[$runId] ?? min((int) ($item['bytesTotal'] ?? 0), $largest ?? PHP_INT_MAX);
                    $item['bytesAdded'] = self::addedAfterRemoval($item);
                }
            }
            unset($item);
        }
        unset($run);
        return $runs;
    }

    /**
     * What a past backup of an item added to storage, once a folder has been taken out of it.
     *
     * How much of it was that folder was never recorded. What is left cannot have added more than
     * its own size at each destination, plus the container's image, so the figure is cut to that.
     *
     * @param array<string,mixed> $item the item as kept in the history, with its new size
     */
    public static function addedAfterRemoval(array $item): int
    {
        $added = (int) ($item['bytesAdded'] ?? 0);
        if (($item['imageSnapshots'] ?? []) !== [] && !isset($item['imageBytesAdded'])) {
            return $added; // From a version that did not note the image's part, which the size does not include.
        }
        $copies = max(1, count((array) ($item['snapshots'] ?? [])));
        return min($added, (int) ($item['bytesTotal'] ?? 0) * $copies + (int) ($item['imageBytesAdded'] ?? 0));
    }

    /** Whether one folder is the other, or lies inside it. */
    public static function overlap(string $a, string $b): bool
    {
        return str_starts_with($a . '/', $b . '/') || str_starts_with($b . '/', $a . '/');
    }

    /**
     * @param list<string>       $notes
     * @param int                $changed how many backups have been changed, across destinations
     * @param array<string,true> $skipped ids of runs that still hold the folder on purpose
     * @param array<string,int>  $sizes   run id => size of the item without the folder
     */
    private function purge(Restic $restic, string $destId, string $destName, string $itemId, string $folder, array &$notes, int &$changed, array &$skipped, array &$sizes): void
    {
        $this->state->step("Reading the backups in $destName");
        $restic->unlock();
        $copies = $restic->snapshots([Restic::TAG, Restic::itemTag($itemId)]);
        $have = array_column($copies, 'id', 'id');
        $indexes = $restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)]);
        $entries = [];
        $finished = [];   // run => the index that does not list the folder, and the copy it points at
        $pointedAt = [];  // run => copy id => how many of the run's indexes point at it
        $unsure = [];     // runs whose indexes cannot all be matched to a copy
        foreach ($indexes as $n => $index) {
            if (($this->cancelled)()) {
                return;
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
            $copy = (string) ($doc['items'][$at]['snapshot'] ?? '');
            $pointedAt[$run][$copy] = ($pointedAt[$run][$copy] ?? 0) + 1;
            if (!isset($have[$copy])) {
                // An index that names a copy in a way this cannot match (a shortened id, or none): nothing of that backup is tidied away.
                $unsure[$run] = true;
            }
            if (in_array($folder, (array) ($doc['items'][$at]['paths'] ?? []), true)) {
                $entries[] = ['index' => $index, 'run' => $run, 'doc' => $doc, 'at' => $at];
            } else {
                $finished[$run] = ['index' => $index['id'], 'copy' => $copy];
            }
        }

        $cleared = 0;
        foreach ($entries as $n => $entry) {
            if (($this->cancelled)()) {
                return;
            }
            ['index' => $index, 'run' => $run, 'doc' => $doc, 'at' => $at] = $entry;
            $this->state->step('Removing it from backup ' . ($n + 1) . ' of ' . count($entries) . " in $destName", $n + 1, count($entries));
            $this->state->progress(['percent' => $n / count($entries) * 100, 'bytesDone' => 0, 'bytesTotal' => 0]);
            $old = (string) $doc['items'][$at]['snapshot'];
            $date = substr($index['time'], 0, 10);
            if (isset($finished[$run])) {
                // Left by a removal that was interrupted: an index without the folder already took this one's place.
                $restic->forgetSnapshots([$index['id']]);
                $pointedAt[$run][$old]--;
                $this->remember(substr($run, 4), $destId, $itemId, $old, $finished[$run]['copy'], $index['id'], $finished[$run]['index'], $this->measure($restic, substr($run, 4), $finished[$run]['copy'], $sizes));
                $cleared++;
                continue;
            }
            if (!isset($have[$old])) {
                $notes[] = "The backup from $date no longer has a copy of this item, so there was nothing to remove from it.";
                continue;
            }
            $remaining = array_values(array_diff((array) $doc['items'][$at]['paths'], [$folder]));
            if ($remaining === []) {
                $skipped[substr($run, 4)] = true;
                $notes[] = "In the backup from $date it is the only folder saved for this item, so that backup was left as it is.";
                continue;
            }
            if (array_filter($remaining, static fn (string $other): bool => self::overlap((string) $other, $folder)) !== []) {
                // Taking it out would take the other folder's files with it, or leave a restore that deletes what it should keep.
                $skipped[substr($run, 4)] = true;
                $notes[] = "In the backup from $date another saved folder of this item contains it or lies inside it, so that backup was left as it is.";
                continue;
            }

            // A copy left by an earlier attempt that stopped before its index was saved would be
            // made again under the same name, and so go unnoticed. Clear such leftovers first.
            $leftovers = $this->loose($copies, [$run => true], $pointedAt, $unsure);
            $restic->forgetSnapshots($leftovers);
            $copies = array_values(array_filter($copies, static fn (array $c): bool => !in_array($c['id'], $leftovers, true)));
            $new = $restic->rewriteWithout($old, $folder);
            $current = $new === '' ? $old : $new;
            $doc['items'][$at]['paths'] = $remaining;
            $doc['items'][$at]['snapshot'] = $current;
            $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            Manifest::parse($json, $this->mountRoot); // never store an index a restore could not read
            $saved = $restic->backupDocument(substr($run, 4), Manifest::ITEM_ID, Manifest::FILENAME, $json, $index['time']);
            if ($restic->dump($saved['snapshot'], '/' . Manifest::FILENAME) !== $json) {
                throw new \RuntimeException('the new index could not be read back, so nothing was removed from this backup');
            }
            $pointedAt[$run][$current] = ($pointedAt[$run][$current] ?? 0) + 1;
            $finished[$run] = ['index' => $saved['snapshot'], 'copy' => $current];
            // The old index goes first: while it exists, the copy it points at must too.
            $restic->forgetSnapshots([$index['id']]);
            $pointedAt[$run][$old]--;
            $this->state->log('Removed from the backup of ' . substr($index['time'], 0, 16));
            $size = $this->measure($restic, substr($run, 4), $current, $sizes);
            $this->remember(substr($run, 4), $destId, $itemId, $old, $current, $index['id'], $saved['snapshot'], $size);
            $changed++;
        }

        // Copies of the item that no index of their backup points at any more: the ones just replaced,
        // and any left behind when an earlier removal was interrupted.
        $loose = $this->loose($copies, $finished, $pointedAt, $unsure);
        if (($this->cancelled)()) {
            return;
        }
        $restic->forgetSnapshots($loose);
        if ($loose !== [] || $cleared > 0) {
            $this->state->step("Freeing the space in $destName");
            $restic->prune();
        }
    }

    /**
     * The item's copies, in the given backups, that no index of their backup points at.
     *
     * @param list<array{id:string,tags:list<string>}> $copies
     * @param array<string,mixed>                      $runs      keyed by run
     * @param array<string,array<string,int>>          $pointedAt
     * @param array<string,true>                       $unsure
     * @return list<string>
     */
    private function loose(array $copies, array $runs, array $pointedAt, array $unsure): array
    {
        $loose = [];
        foreach ($copies as $copy) {
            $run = self::runOf($copy);
            // Only in a backup that has an index naming a copy that exists: otherwise nothing is known to replace this one.
            if ($run !== '' && isset($runs[$run]) && !isset($unsure[$run]) && array_sum($pointedAt[$run] ?? []) > 0 && ($pointedAt[$run][$copy['id']] ?? 0) <= 0) {
                $loose[] = $copy['id'];
            }
        }
        return $loose;
    }

    /**
     * @param array<string,int> $sizes
     */
    private function measure(Restic $restic, string $runId, string $copy, array &$sizes): ?int
    {
        try {
            return $sizes[$runId] = $restic->restoreSize($copy);
        } catch (Throwable) {
            return null; // Only for the figures shown in the history.
        }
    }

    /**
     * Keeps this server's own record of the backup pointing at what is stored.
     */
    private function remember(string $runId, string $destId, string $itemId, string $old, string $new, string $oldIndex, string $newIndex, ?int $size): void
    {
        $this->history->change(static function (array $runs) use ($runId, $destId, $itemId, $old, $new, $oldIndex, $newIndex, $size): array {
            foreach ($runs as &$run) {
                if (($run['id'] ?? '') !== $runId || !is_array($run['items'] ?? null)) {
                    continue;
                }
                foreach ($run['items'] as &$item) {
                    if (($item['id'] ?? '') === $itemId && ($item['snapshots'][$destId] ?? '') === $old) {
                        $item['snapshots'][$destId] = $new;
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
