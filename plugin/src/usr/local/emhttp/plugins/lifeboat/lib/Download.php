<?php

declare(strict_types=1);

namespace Lifeboat;

use InvalidArgumentException;
use Throwable;

/**
 * Sends one large file to the browser as it arrives, or a readable message when it cannot start.
 */
final class Download
{
    /**
     * @param callable():array{filename:string,bytes:int,send:\Closure(callable(string):void):void} $prepare
     * @param callable(string,int):void $header sends one header, with the status code of the answer
     * @param callable(string):void     $emit   sends a piece of the body
     * @return Throwable|null what went wrong, for the server's log
     */
    public static function send(callable $prepare, callable $header, callable $emit): ?Throwable
    {
        $started = false;
        try {
            $file = $prepare();
            $file['send'](static function (string $chunk) use (&$started, $file, $header, $emit): void {
                if (!$started) {
                    // Only once there is something to send: until then a failure can still be explained.
                    $started = true;
                    $header('Content-Type: application/zip', 200);
                    $header('Content-Disposition: attachment; filename="' . $file['filename'] . '"', 200);
                    $header('Content-Length: ' . $file['bytes'], 200);
                    // Passed on as it arrives. Otherwise the web server would collect it in memory first.
                    $header('X-Accel-Buffering: no', 200);
                }
                $emit($chunk);
            });
            return null;
        } catch (Throwable $e) {
            // Once data has been sent, the missing rest tells the browser that the download failed.
            if (!$started) {
                $header('Content-Type: text/plain; charset=utf-8', $e instanceof InvalidArgumentException ? 400 : 500);
                $emit('The download could not start: ' . $e->getMessage());
            }
            return $e;
        }
    }
}
