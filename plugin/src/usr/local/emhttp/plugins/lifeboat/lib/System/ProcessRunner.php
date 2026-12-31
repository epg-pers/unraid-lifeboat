<?php

declare(strict_types=1);

namespace Lifeboat\System;

use RuntimeException;

/**
 * Runs real processes. A stop check lets a running job be cancelled between output lines.
 */
final class ProcessRunner implements Runner
{
    public const CANCELLED = 130;
    public const TIMED_OUT = 124;
    /** Seconds a cancelled process gets to exit cleanly before it is killed. */
    private const GRACE = 20;
    /** Error output is kept for messages; anything beyond this is noise. */
    private const MAX_STDERR = 262144;

    /** @var (callable():bool)|null */
    private $shouldStop;

    /**
     * @param (callable():bool)|null $shouldStop
     */
    public function __construct(?callable $shouldStop = null)
    {
        $this->shouldStop = $shouldStop;
    }

    /**
     * The environment without what the web server adds to describe the request being answered.
     *
     * Inside the web UI, PHP reports the request (REQUEST_METHOD, HTTP_HOST, ...) as environment
     * variables. Handed on to a command they do harm: Unraid's plugin tool prints nothing when it
     * sees REQUEST_METHOD, and HTTP_PROXY, which a browser can set with a Proxy header, would
     * redirect a download.
     *
     * @param array<string,string> $env
     * @return array<string,string>
     */
    public static function ownEnvironment(array $env): array
    {
        $request = '/^(HTTP_|REQUEST_|CONTENT_|SERVER_|REMOTE_|SCRIPT_|DOCUMENT_|REDIRECT_|FCGI_|PATH_INFO$|PATH_TRANSLATED$|QUERY_STRING$|GATEWAY_INTERFACE$|PHP_SELF$|HTTPS$|ORIG_)/';
        return array_filter($env, static fn (string $name): bool => preg_match($request, $name) !== 1, ARRAY_FILTER_USE_KEY);
    }

    public function run(array $argv, array $env = [], ?string $stdin = null, ?callable $onLine = null, int $timeout = 0, ?string $cwd = null, ?callable $onChunk = null): ProcResult
    {
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $fullEnv = array_merge(self::ownEnvironment(getenv()), $env);
        $proc = proc_open($argv, $spec, $pipes, $cwd, $fullEnv);
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not start ' . $argv[0]);
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = '';
        $err = '';
        $pending = '';
        $cancelled = false;
        $cancelledAt = 0.0;
        $killed = false;
        $interrupted = 0;
        $timedOut = false;
        $deadline = $timeout > 0 ? microtime(true) + $timeout : null;
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        while ($open !== []) {
            $read = array_values($open);
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                // A signal interrupts the wait; that is not the end of the output.
                if (++$interrupted > 100) {
                    break;
                }
                $read = [];
            } else {
                $interrupted = 0;
            }
            foreach ($read as $stream) {
                $chunk = (string) fread($stream, 65536);
                $isOut = $stream === $pipes[1];
                if ($chunk === '' && feof($stream)) {
                    unset($open[$isOut ? 1 : 2]);
                    continue;
                }
                if (!$isOut) {
                    $err = substr($err . $chunk, -self::MAX_STDERR);
                } elseif ($onChunk !== null) {
                    $onChunk($chunk);
                } elseif ($onLine === null) {
                    $out .= $chunk;
                } else {
                    // Streamed output is handed on line by line and never kept:
                    // a long backup prints progress for hours.
                    $pending .= $chunk;
                    while (($pos = strpos($pending, "\n")) !== false) {
                        $onLine(substr($pending, 0, $pos));
                        $pending = substr($pending, $pos + 1);
                    }
                }
            }
            if (!$cancelled && !$timedOut && $this->shouldStop !== null && ($this->shouldStop)()) {
                $cancelled = true;
                $cancelledAt = microtime(true);
                proc_terminate($proc, 15);
            }
            if ($cancelled && !$killed && microtime(true) - $cancelledAt > self::GRACE) {
                $killed = true;
                proc_terminate($proc, 9);
            }
            if (!$cancelled && !$timedOut && $deadline !== null && microtime(true) > $deadline) {
                $timedOut = true;
                proc_terminate($proc, 9);
            }
        }
        if ($onLine !== null && $pending !== '') {
            $onLine($pending);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return new ProcResult(match (true) {
            $cancelled => self::CANCELLED,
            $timedOut => self::TIMED_OUT,
            default => $code,
        }, $out, $err);
    }
}
