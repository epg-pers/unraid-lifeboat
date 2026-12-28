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

    public static function itemTag(string $itemId): string
    {
        return 'item=' . $itemId;
    }

    public function exists(): bool
    {
        $result = $this->exec(['cat', 'config'], null, null, $this->quickTimeout);
        if ($result->ok()) {
            return true;
        }
        // Exit code 10 means "repository does not exist"; anything else is a real error.
        if ($result->code === 10 || preg_match('/does not exist|Is there a repository at|key does not exist|no such file/i', $result->stderr) === 1) {
            return false;
        }
        throw new ResticException(self::explain($result));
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
    public function backup(string $itemId, array $paths, array $excludes = [], ?callable $onProgress = null): array
    {
        $args = ['backup', '--json', '--host', self::HOST, '--tag', self::TAG, '--tag', self::itemTag($itemId)];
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
    public function backupDocument(string $itemId, string $filename, string $content): array
    {
        $args = ['backup', '--json', '--host', self::HOST, '--tag', self::TAG, '--tag', self::itemTag($itemId),
            '--stdin', '--stdin-filename', $filename];
        return $this->runBackup($args, $content, null);
    }

    /**
     * @param list<string> $args
     * @param (callable(array<string,mixed>):void)|null $onProgress
     * @return array{snapshot:string,bytesAdded:int,bytesTotal:int,files:int,partial:bool,errors:list<string>}
     */
    private function runBackup(array $args, ?string $stdin, ?callable $onProgress): array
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
        });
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
        return $this->must($this->exec(['dump', $snapshot, $file], null, null, $this->quickTimeout * 5))->stdout;
    }

    /**
     * @param list<string>                              $includes limit the restore to these paths
     * @param (callable(array<string,mixed>):void)|null $onProgress
     */
    public function restore(string $snapshot, string $target, array $includes = [], bool $verify = false, ?callable $onProgress = null): void
    {
        $args = ['restore', $snapshot, '--json', '--target', $target];
        foreach ($includes as $path) {
            $args[] = '--include';
            $args[] = $path;
        }
        if ($verify) {
            $args[] = '--verify';
        }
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
     * Applies the retention policy to every item and removes unreferenced data.
     *
     * @param array{daily:int,weekly:int,monthly:int} $keep
     */
    public function forget(array $keep): void
    {
        $args = ['forget', '--tag', self::TAG, '--group-by', 'tags', '--prune', '--keep-daily', (string) max(1, $keep['daily'])];
        if ($keep['weekly'] > 0) {
            array_push($args, '--keep-weekly', (string) $keep['weekly']);
        }
        if ($keep['monthly'] > 0) {
            array_push($args, '--keep-monthly', (string) $keep['monthly']);
        }
        $this->must($this->exec($args));
    }

    public function check(): void
    {
        $this->must($this->exec(['check']));
    }

    /**
     * @return array{bytes:int,snapshots:int}
     */
    public function stats(): array
    {
        $result = $this->must($this->exec(['stats', '--mode', 'raw-data', '--json']));
        $data = (array) json_decode($result->stdout, true);
        return ['bytes' => (int) ($data['total_size'] ?? 0), 'snapshots' => (int) ($data['snapshots_count'] ?? 0)];
    }

    public function unlock(): void
    {
        $this->exec(['unlock'], null, null, $this->quickTimeout);
    }

    /**
     * @param list<string>                $args
     * @param (callable(string):void)|null $onLine
     */
    private function exec(array $args, ?string $stdin = null, ?callable $onLine = null, int $timeout = 0): ProcResult
    {
        Files::ensureDir($this->cacheDir);
        $argv = [$this->binary, '--repo', $this->repository, '--cache-dir', $this->cacheDir];
        foreach ($this->options as $option) {
            $argv[] = '-o';
            $argv[] = $option;
        }
        array_push($argv, ...$args);
        return $this->runner->run($argv, $this->env + ['RESTIC_PASSWORD' => $this->password], $stdin, $onLine, $timeout);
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
     * @param list<string> $errors
     */
    private static function explain(ProcResult $result, array $errors = []): string
    {
        $text = $result->stderr . "\n" . $result->stdout;
        return match (true) {
            $result->code === 130 => 'Cancelled.',
            $result->code === 124 => 'The destination did not respond in time.',
            $result->code === 12 || str_contains($text, 'wrong password') => 'The encryption password is wrong for this destination.',
            $result->code === 11 || str_contains($text, 'unable to create lock') => 'The destination is locked by another backup. Try again in a few minutes.',
            preg_match('/InvalidAccessKeyId|SignatureDoesNotMatch|Access Denied|AccessDenied|Unauthorized|403 Forbidden|401/i', $text) === 1 => 'The storage provider rejected the access keys.',
            preg_match('/NoSuchBucket|bucket does not exist/i', $text) === 1 => 'That bucket does not exist.',
            preg_match('/no such host|dial tcp|connection refused|i\/o timeout|network is unreachable/i', $text) === 1 => 'Could not reach the storage provider. Check the internet connection and the endpoint.',
            $result->code === 10 => 'No Lifeboat backups were found at this destination.',
            $errors !== [] => $errors[0],
            default => $result->errorLine(),
        };
    }
}
