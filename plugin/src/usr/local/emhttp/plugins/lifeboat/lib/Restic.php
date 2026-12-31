<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ProcResult;
use Lifeboat\System\Runner;

/**
 * A thin, typed wrapper around the restic binary for one repository.
 */
final class Restic
{
    public const HOST = 'lifeboat';
    public const TAG = 'lifeboat';
    /** How long to wait for another program to finish with the repository before giving up. */
    private const LOCK_WAIT = '5m';

    /** @var array<string,string> set around a single call that needs it */
    private array $callEnv = [];

    /**
     * @param array<string,string> $env
     * @param list<string>         $options extra "-o key=value" options
     */
    public function __construct(
        private readonly Runner $runner,
        private readonly string $binary,
        private readonly string $repository,
        private readonly string $password,
        private readonly array $env,
        private readonly string $cacheDir,
        private readonly array $options = [],
        private readonly int $uploadKbps = 0,
        private readonly int $quickTimeout = 120,
    ) {
    }

    /**
     * The internet host this repository is stored at, or '' for a local folder.
     */
    public function host(): string
    {
        return preg_match('#^[a-z0-9]+:https?://([^/:]+)#i', $this->repository, $m) === 1 ? $m[1] : '';
    }

    /** The longest one image may take to save or load. */
    private const STREAM_TIMEOUT = 6 * 3600;

    /** How a message starts when the command supplying the data failed, rather than the storage. */
    public const COMMAND_FAILED = 'The data could not be read: ';

    public const MISSING = 'missing';
    public const READY = 'ready';
    public const WRONG_PASSWORD = 'wrong-password';

    public static function itemTag(string $itemId): string
    {
        return 'item=' . $itemId;
    }

    public static function runTag(string $runId): string
    {
        return 'run=' . $runId;
    }

    /**
     * Looks at the destination without changing it.
     *
     * @return self::MISSING|self::READY|self::WRONG_PASSWORD
     */
    public function probe(): string
    {
        $result = $this->exec(['cat', 'config'], null, null, $this->quickTimeout);
        if ($result->ok()) {
            return self::READY;
        }
        if ($result->code === 12) {
            return self::WRONG_PASSWORD;
        }
        // A missing bucket must be reported, not treated as an empty destination.
        if (preg_match('/NoSuchBucket|bucket does not exist/i', $result->stderr) === 1) {
            throw new ResticException(self::explain($result));
        }
        // Exit code 10 means "repository does not exist"; anything else is a real error.
        if ($result->code === 10 || preg_match('/Is there a repository at|key does not exist|no such file or directory/i', $result->stderr) === 1) {
            return self::MISSING;
        }
        throw new ResticException(self::explain($result));
    }

    public function exists(): bool
    {
        return match ($this->probe()) {
            self::READY => true,
            self::MISSING => false,
            default => throw new ResticException('The encryption password is wrong for this destination.'),
        };
    }

    public function init(): void
    {
        $this->must($this->exec(['init'], null, null, $this->quickTimeout));
    }

    /**
     * @param list<string>                              $paths
     * @param list<string>                              $excludes
     * @param (callable(array<string,mixed>):void)|null $onProgress
     * @return array{snapshot:string,bytesAdded:int,bytesTotal:int,files:int,partial:bool,errors:list<string>}
     */
    public function backup(string $runId, string $itemId, array $paths, array $excludes = [], ?callable $onProgress = null): array
    {
        $args = ['backup', '--json', '--host', self::HOST, '--tag', self::TAG, '--tag', self::itemTag($itemId), '--tag', self::runTag($runId)];
        foreach ($excludes as $pattern) {
            $args[] = '--exclude';
            $args[] = $pattern;
        }
        if ($this->uploadKbps > 0) {
            $args[] = '--limit-upload';
            $args[] = (string) $this->uploadKbps;
        }
        $args[] = '--';
        array_push($args, ...$paths);
        return $this->runBackup($args, null, $onProgress);
    }

    /**
     * Stores a single small document (such as the manifest) as its own snapshot.
     *
     * @return array{snapshot:string,bytesAdded:int,bytesTotal:int,files:int,partial:bool,errors:list<string>}
     */
    public function backupDocument(string $runId, string $itemId, string $filename, string $content, ?string $time = null): array
    {
        $args = ['backup', '--json', '--host', self::HOST, '--tag', self::TAG, '--tag', self::itemTag($itemId), '--tag', self::runTag($runId),
            '--stdin', '--stdin-filename', $filename];
        if ($time !== null) {
            // A document that replaces an older one keeps its date, so the backup stays where it was in the list.
            // Given and read as UTC, so it does not depend on which time zone PHP and the engine each think they are in.
            array_push($args, '--time', (new \DateTimeImmutable($time))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
            $this->callEnv = ['TZ' => 'UTC'];
        }
        try {
            return $this->runBackup($args, $content, null);
        } finally {
            $this->callEnv = [];
        }
    }

    /**
     * Writes a copy of a snapshot that leaves one folder out. The original stays until it is forgotten.
     *
     * @return string the id of the copy, or '' when the snapshot does not hold the folder
     */
    public function rewriteWithout(string $snapshot, string $folder): string
    {
        $before = array_column($this->snapshots(), null, 'id');
        if (!isset($before[$snapshot])) {
            throw new ResticException('the copy to rewrite could not be found');
        }
        // The engine reads this as a pattern, so characters with a meaning in patterns are taken literally.
        $this->must($this->exec(['rewrite', '--retry-lock', self::LOCK_WAIT, '--exclude', addcslashes($folder, '\\*?['), '--', $snapshot], null, null, $this->quickTimeout * 30));
        // Found by looking, not by reading the engine's messages, whose wording is not a promise.
        $made = array_values(array_filter($this->snapshots(), static fn (array $s): bool => !isset($before[$s['id']])));
        if ($made === []) {
            return '';
        }
        // It must be the copy of this snapshot: same labels and same moment. Anything else was written by someone else.
        if (count($made) > 1 || array_diff($before[$snapshot]['tags'], $made[0]['tags']) !== [] || $made[0]['time'] !== $before[$snapshot]['time']) {
            throw new ResticException('an unexpected snapshot appeared while rewriting, so nothing further was changed');
        }
        return $made[0]['id'];
    }

    /**
     * @param list<string> $snapshots
     */
    public function forgetSnapshots(array $snapshots): void
    {
        foreach (array_chunk($snapshots, 200) as $chunk) {
            $this->must($this->exec(array_merge(['forget', '--retry-lock', self::LOCK_WAIT, '--'], $chunk), null, null, $this->quickTimeout * 5));
        }
    }

    /** Deletes stored data that no snapshot uses any more. */
    public function prune(): void
    {
        // The web UI reads the destination's size now and then; wait for it rather than give up.
        $this->must($this->exec(['prune', '--retry-lock', self::LOCK_WAIT]));
    }

    /** How many bytes a restore of this snapshot would write. */
    public function restoreSize(string $snapshot): int
    {
        $result = $this->must($this->exec(['stats', '--mode', 'restore-size', '--json', '--', $snapshot], null, null, $this->quickTimeout * 5));
        return (int) (((array) json_decode($result->stdout, true))['total_size'] ?? 0);
    }

    /**
     * Stores whatever a command writes to its output as one file, without holding it in memory or on disk.
     *
     * @param list<string>                              $command
     * @param (callable(array<string,mixed>):void)|null $onProgress
     * @param string|null                               $folder where the command runs, when it matters
     * @return array{snapshot:string,bytesAdded:int,bytesTotal:int,files:int,partial:bool,errors:list<string>}
     */
    public function backupOutput(string $runId, string $itemId, string $filename, array $command, ?callable $onProgress = null, ?string $folder = null): array
    {
        $args = ['backup', '--json', '--host', self::HOST, '--tag', self::TAG, '--tag', self::itemTag($itemId), '--tag', self::runTag($runId)];
        if ($this->uploadKbps > 0) {
            $args[] = '--limit-upload';
            $args[] = (string) $this->uploadKbps;
        }
        array_push($args, '--stdin-from-command', '--stdin-filename', $filename, '--', ...$command);
        $result = $this->runBackup($args, null, $onProgress, self::STREAM_TIMEOUT, $folder);
        if ($result['partial']) {
            // Half a stream is not a file.
            throw new ResticException('the command stopped before its output was complete');
        }
        return $result;
    }

    /**
     * Hands one stored file to a command's input, without holding it in memory or on disk.
     *
     * @param list<string> $command
     */
    public function pipe(string $snapshot, string $file, array $command, int $timeout = self::STREAM_TIMEOUT): void
    {
        Files::ensureDir($this->cacheDir);
        $argv = [$this->binary, '--repo', $this->repository, '--cache-dir', $this->cacheDir];
        foreach ($this->options as $option) {
            $argv[] = '-o';
            $argv[] = $option;
        }
        array_push($argv, 'dump', '--', $snapshot, $file);
        $quote = static fn (array $words): string => implode(' ', array_map('escapeshellarg', $words));
        // pipefail: a download that breaks off must not look like a complete file to the reader.
        // The shell leads its own process group (setsid), so that being told to stop, it can stop both
        // programs; each also has its own time limit, because killing the shell alone would leave them running.
        // --foreground keeps the time limit in the shell's group; without it, it would not hear the shell stop it.
        $script = 'set -o pipefail; '
            . 'T="timeout"; timeout --foreground 1 true 2>/dev/null && T="timeout --foreground"; '
            . 'trap \'trap - TERM INT; kill -s TERM -- -$$ 2>/dev/null; exit 143\' TERM INT; '
            . "{ \$T $timeout " . $quote($argv) . " | \$T $timeout " . $quote($command) . '; } & wait $!';
        // Unraid has bash; a smaller system's own shell understands pipefail too.
        $shell = is_executable('/bin/bash') ? '/bin/bash' : '/bin/sh';
        $this->must($this->runner->run(['setsid', $shell, '-c', $script], $this->env + ['RESTIC_PASSWORD' => $this->password], null, null, $timeout + 60));
    }

    /**
     * Hands over one stored file piece by piece, exactly as it is, without holding it in memory or on disk.
     *
     * @param callable(string):void $onChunk
     */
    public function stream(string $snapshot, string $file, callable $onChunk): void
    {
        // No lock is taken: a browser that goes away would leave one behind, and it would hold up the next clean-up.
        $this->must($this->exec(['dump', '--no-lock', '--', $snapshot, $file], null, null, 0, null, $onChunk));
    }

    /**
     * @param list<string> $args
     * @param (callable(array<string,mixed>):void)|null $onProgress
     * @return array{snapshot:string,bytesAdded:int,bytesTotal:int,files:int,partial:bool,errors:list<string>}
     */
    private function runBackup(array $args, ?string $stdin, ?callable $onProgress, int $timeout = 0, ?string $folder = null): array
    {
        $summary = null;
        $errors = [];
        $result = $this->exec($args, $stdin, static function (string $line) use (&$summary, &$errors, $onProgress): void {
            $msg = json_decode($line, true);
            if (!is_array($msg)) {
                return;
            }
            $type = $msg['message_type'] ?? '';
            if ($type === 'summary') {
                $summary = $msg;
            } elseif ($type === 'error') {
                $errors[] = trim(($msg['item'] ?? '') . ': ' . ($msg['error']['message'] ?? $msg['error'] ?? 'error'), ': ');
            } elseif ($type === 'status' && $onProgress !== null) {
                $onProgress([
                    'percent' => (float) ($msg['percent_done'] ?? 0) * 100,
                    'bytesDone' => (int) ($msg['bytes_done'] ?? 0),
                    'bytesTotal' => (int) ($msg['total_bytes'] ?? 0),
                ]);
            }
        }, $timeout, $folder);
        // Depending on the version, per-file errors arrive on either stream.
        foreach (explode("\n", $result->stderr) as $line) {
            $msg = $line !== '' && $line[0] === '{' ? json_decode($line, true) : null;
            if (is_array($msg) && ($msg['message_type'] ?? '') === 'error') {
                $errors[] = trim(($msg['item'] ?? '') . ': ' . ($msg['error']['message'] ?? 'error'), ': ');
            }
        }
        // Exit code 3: the snapshot was saved but some files could not be read.
        if (!in_array($result->code, [0, 3], true) || $summary === null || empty($summary['snapshot_id'])) {
            throw new ResticException(self::explain($result, $errors));
        }
        return [
            'snapshot' => (string) $summary['snapshot_id'],
            'bytesAdded' => (int) ($summary['data_added_packed'] ?? $summary['data_added'] ?? 0),
            'bytesTotal' => (int) ($summary['total_bytes_processed'] ?? 0),
            'files' => (int) ($summary['total_files_processed'] ?? 0),
            'partial' => $result->code === 3,
            'errors' => array_slice($errors, 0, 20),
        ];
    }

    /**
     * @param list<string> $tags every tag must match
     * @return list<array{id:string,time:string,tags:list<string>,paths:list<string>,size:int}>
     */
    public function snapshots(array $tags = []): array
    {
        $args = ['snapshots', '--json'];
        if ($tags !== []) {
            $args[] = '--tag';
            $args[] = implode(',', $tags);
        }
        $result = $this->must($this->exec($args, null, null, $this->quickTimeout * 5));
        $list = [];
        foreach ((array) json_decode($result->stdout, true) as $snap) {
            $list[] = [
                'id' => (string) $snap['id'],
                'time' => (string) $snap['time'],
                'tags' => array_values((array) ($snap['tags'] ?? [])),
                'paths' => array_values((array) ($snap['paths'] ?? [])),
                'size' => (int) ($snap['summary']['total_bytes_processed'] ?? 0),
            ];
        }
        usort($list, static fn (array $a, array $b): int => strcmp($a['time'], $b['time']));
        return $list;
    }

    public function dump(string $snapshot, string $file): string
    {
        return $this->must($this->exec(['dump', '--', $snapshot, $file], null, null, $this->quickTimeout * 5))->stdout;
    }

    /**
     * @param list<string>                              $includes limit the restore to these paths
     * @param (callable(array<string,mixed>):void)|null $onProgress
     */
    public function restore(string $snapshot, string $target, array $includes = [], bool $verify = false, ?callable $onProgress = null, bool $sparse = false): void
    {
        $args = ['restore', '--json', '--target', $target];
        if ($sparse) {
            $args[] = '--sparse'; // empty stretches of a disk image take no space
        }
        foreach ($includes as $path) {
            $args[] = '--include';
            $args[] = $path;
        }
        if ($verify) {
            $args[] = '--verify';
        }
        array_push($args, '--', $snapshot);
        $this->must($this->exec($args, null, static function (string $line) use ($onProgress): void {
            $msg = json_decode($line, true);
            if (is_array($msg) && ($msg['message_type'] ?? '') === 'status' && $onProgress !== null) {
                $onProgress([
                    'percent' => (float) ($msg['percent_done'] ?? 0) * 100,
                    'bytesDone' => (int) ($msg['bytes_restored'] ?? 0),
                    'bytesTotal' => (int) ($msg['total_bytes'] ?? 0),
                ]);
            }
        }));
    }

    /**
     * Applies the retention policy to whole backup runs, so a run that is still
     * listed can always be restored in full.
     *
     * The policy is applied to the run indexes (manifests). Item snapshots are
     * then kept or removed with the run they belong to.
     *
     * @param array{daily:int,weekly:int,monthly:int} $keep
     */
    public function forget(array $keep): void
    {
        $args = ['forget', '--tag', self::TAG . ',' . self::itemTag(Manifest::ITEM_ID), '--group-by', '', '--keep-daily', (string) max(1, $keep['daily'])];
        if ($keep['weekly'] > 0) {
            array_push($args, '--keep-weekly', (string) $keep['weekly']);
        }
        if ($keep['monthly'] > 0) {
            array_push($args, '--keep-monthly', (string) $keep['monthly']);
        }
        $this->must($this->exec($args));

        $keptRuns = [];
        $candidates = [];
        foreach ($this->snapshots([self::TAG]) as $snap) {
            $run = null;
            foreach ($snap['tags'] as $tag) {
                if (str_starts_with($tag, 'run=')) {
                    $run = $tag;
                }
            }
            if ($run === null) {
                continue; // made before runs were tagged: left alone
            }
            if (in_array(self::itemTag(Manifest::ITEM_ID), $snap['tags'], true)) {
                $keptRuns[$run] = true;
            } else {
                $candidates[$snap['id']] = $run;
            }
        }
        $orphans = array_keys(array_filter($candidates, static fn (string $run): bool => !isset($keptRuns[$run])));
        foreach (array_chunk($orphans, 200) as $chunk) {
            $this->must($this->exec(array_merge(['forget', '--'], $chunk)));
        }
        $this->must($this->exec(['prune']));
    }

    /**
     * @param string $readSubset also read back this share of the stored data, such as "2%"
     */
    public function check(string $readSubset = ''): void
    {
        $args = ['check'];
        if ($readSubset !== '') {
            $args[] = '--read-data-subset=' . $readSubset;
        }
        $this->must($this->exec($args));
    }

    /**
     * @return array{bytes:int,snapshots:int}
     */
    public function stats(?int $timeout = null): array
    {
        $result = $this->must($this->exec(['stats', '--mode', 'raw-data', '--json'], null, null, $timeout ?? $this->quickTimeout * 5));
        $data = json_decode($result->stdout, true);
        if (!is_array($data) || !isset($data['total_size'])) {
            // Better no figure than a zero that would be shown as an empty destination.
            throw new \RuntimeException('The backup engine did not report a size.');
        }
        return ['bytes' => (int) $data['total_size'], 'snapshots' => (int) ($data['snapshots_count'] ?? 0)];
    }

    /** Removes locks left behind by a process that no longer exists. Locks still in use are kept. */
    public function unlock(): void
    {
        $this->exec(['unlock'], null, null, $this->quickTimeout);
    }

    /**
     * @param list<string>                $args
     * @param (callable(string):void)|null $onLine
     * @param (callable(string):void)|null $onChunk
     */
    private function exec(array $args, ?string $stdin = null, ?callable $onLine = null, int $timeout = 0, ?string $cwd = null, ?callable $onChunk = null): ProcResult
    {
        Files::ensureDir($this->cacheDir);
        $argv = [$this->binary, '--repo', $this->repository, '--cache-dir', $this->cacheDir];
        foreach ($this->options as $option) {
            $argv[] = '-o';
            $argv[] = $option;
        }
        array_push($argv, ...$args);
        return $this->runner->run($argv, $this->callEnv + $this->env + ['RESTIC_PASSWORD' => $this->password, 'RESTIC_PROGRESS_FPS' => '1'], $stdin, $onLine, $timeout, $cwd, $onChunk);
    }

    private function must(ProcResult $result): ProcResult
    {
        if (!$result->ok()) {
            throw new ResticException(self::explain($result));
        }
        return $result;
    }

    /**
     * Turns restic's errors into something a person can act on.
     *
     * Only the error stream is read: standard output is progress data and
     * would match almost any pattern.
     *
     * @param list<string> $errors
     */
    private static function explain(ProcResult $result, array $errors = []): string
    {
        $text = self::errorText($result->stderr);
        $last = trim((string) strrchr("\n" . trim($text), "\n"));
        return match (true) {
            $result->code === 130 => 'Cancelled.',
            $result->code === 124 => 'The destination did not respond in time.',
            $result->code === 12 || str_contains($text, 'wrong password') => 'The encryption password is wrong for this destination.',
            $result->code === 11 || str_contains($text, 'unable to create lock') => 'The destination is locked by another backup. Try again in a few minutes.',
            preg_match('/NoSuchBucket|bucket does not exist/i', $text) === 1 => 'That bucket does not exist.',
            preg_match('/InvalidAccessKeyId|SignatureDoesNotMatch|Access ?Denied|\\b(401 Unauthorized|403 Forbidden)\\b/i', $text) === 1 => 'The storage provider rejected the access keys.',
            preg_match('/no such host|dial tcp|connection refused|i\\/o timeout|network is unreachable/i', $text) === 1 => 'Could not reach the storage provider. Check the internet connection and the endpoint.',
            $result->code === 10 => 'No Lifeboat backups were found at this destination.',
            preg_match('/no space left on device/i', $text) === 1 => 'The disk is full.',
            // What the command itself said names the file at fault; the engine only knows its exit code.
            str_contains($text, 'command failed: ') => self::COMMAND_FAILED
                . (preg_match_all('/^subprocess .+?: (.*\S)/m', $text, $m) > 0 ? end($m[1]) : 'the command stopped early') . '.',
            $errors !== [] => $errors[0],
            $last !== '' => $last,
            default => 'The backup engine stopped with code ' . $result->code . '.',
        };
    }

    /**
     * In JSON mode restic reports failures as JSON lines; this reduces them to their messages.
     */
    private static function errorText(string $stderr): string
    {
        $lines = [];
        foreach (explode("\n", $stderr) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $msg = $line[0] === '{' ? json_decode($line, true) : null;
            $lines[] = is_array($msg) && isset($msg['message']) && is_string($msg['message']) ? $msg['message'] : $line;
        }
        return implode("\n", $lines);
    }
}
