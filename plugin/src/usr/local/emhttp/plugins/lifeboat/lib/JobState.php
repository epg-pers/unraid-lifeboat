<?php

declare(strict_types=1);

namespace Lifeboat;

/**
 * Progress of the running job, written to a small file the web UI polls.
 */
final class JobState
{
    private const LOG_LINES = 300;

    /** @var array<string,mixed> */
    private array $state;
    private float $lastWrite = 0.0;
    /** @var resource|null */
    private $logHandle = null;

    public function __construct(private readonly Paths $paths, string $type, string $id)
    {
        $this->state = [
            'id' => $id,
            'type' => $type,
            'status' => 'running',
            'started' => time(),
            'finished' => null,
            'pid' => getmypid(),
            'step' => 'Starting',
            'itemIndex' => 0,
            'itemCount' => 0,
            'percent' => 0,
            'bytesDone' => 0,
            'bytesTotal' => 0,
            'log' => [],
        ];
        Files::ensureDir($paths->logDir);
        $handle = @fopen($paths->logDir . '/' . $id . '.log', 'ab');
        $this->logHandle = $handle === false ? null : $handle;
        $this->pruneLogs();
        $this->write(true);
    }

    public static function newId(string $type): string
    {
        return $type . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
    }

    public function step(string $step, ?int $itemIndex = null, ?int $itemCount = null): void
    {
        $this->state['step'] = $step;
        $this->state['percent'] = 0;
        $this->state['bytesDone'] = 0;
        $this->state['bytesTotal'] = 0;
        if ($itemIndex !== null) {
            $this->state['itemIndex'] = $itemIndex;
        }
        if ($itemCount !== null) {
            $this->state['itemCount'] = $itemCount;
        }
        $this->log($step);
    }

    /**
     * @param array{percent:float,bytesDone:int,bytesTotal:int} $progress
     */
    public function progress(array $progress): void
    {
        $this->state['percent'] = round($progress['percent'], 1);
        $this->state['bytesDone'] = $progress['bytesDone'];
        $this->state['bytesTotal'] = $progress['bytesTotal'];
        $this->write(false);
    }

    public function log(string $line): void
    {
        $stamped = date('H:i:s') . '  ' . $line;
        $this->state['log'][] = $stamped;
        if (count($this->state['log']) > self::LOG_LINES) {
            $this->state['log'] = array_slice($this->state['log'], -self::LOG_LINES);
        }
        if ($this->logHandle !== null) {
            fwrite($this->logHandle, date('Y-m-d ') . $stamped . "\n");
        }
        $this->write(true);
    }

    public function finish(string $status, string $step): void
    {
        $this->state['status'] = $status;
        $this->state['finished'] = time();
        $this->state['percent'] = 100;
        $this->log($step);
        $this->state['step'] = $step;
        $this->write(true);
    }

    /**
     * @return array<string,mixed>|null the last known job, with a crashed job marked as failed
     */
    public static function read(Paths $paths): ?array
    {
        $state = Files::readJson($paths->jobFile());
        if ($state === null) {
            return null;
        }
        if (isset($state['starting'])) {
            // Written by the web request; the worker replaces it within a second or two.
            if (time() - (int) $state['starting'] > 30) {
                $state['status'] = 'failed';
                $state['step'] = 'The job did not start. Check the Unraid system log.';
                $state['finished'] = (int) $state['starting'] + 30;
            }
            return $state;
        }
        if (($state['status'] ?? '') === 'running' && !self::alive((int) ($state['pid'] ?? 0))) {
            $state['status'] = 'failed';
            $state['step'] = 'The job stopped unexpectedly.';
            $state['finished'] = $state['finished'] ?? time();
        }
        return $state;
    }

    private static function alive(int $pid): bool
    {
        return $pid > 0 && is_dir('/proc/' . $pid);
    }

    private function write(bool $force): void
    {
        $now = microtime(true);
        if (!$force && $now - $this->lastWrite < 1.0) {
            return;
        }
        $this->lastWrite = $now;
        Files::writeJson($this->paths->jobFile(), $this->state);
    }

    private function pruneLogs(): void
    {
        $logs = glob($this->paths->logDir . '/*.log') ?: [];
        sort($logs);
        foreach (array_slice($logs, 0, max(0, count($logs) - 20)) as $old) {
            @unlink($old);
        }
    }
}
