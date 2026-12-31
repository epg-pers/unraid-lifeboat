<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use InvalidArgumentException;
use Lifeboat\Download;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * What the browser is told when a download works, cannot start, or breaks off.
 */
final class DownloadTest extends TestCase
{
    /** @var list<string> */
    private array $headers = [];
    private int $status = 0;
    private string $body = '';

    /**
     * @param callable(callable(string):void):void $send
     */
    private function send(callable $send, ?Throwable $refused = null): ?Throwable
    {
        return Download::send(
            static function () use ($send, $refused): array {
                if ($refused !== null) {
                    throw $refused;
                }
                return ['filename' => 'tower.zip', 'bytes' => 6, 'send' => $send(...)];
            },
            function (string $line, int $status): void {
                $this->headers[] = $line;
                $this->status = $status;
            },
            function (string $chunk): void {
                $this->body .= $chunk;
            }
        );
    }

    public function testAFileIsSentWithItsNameAndSize(): void
    {
        self::assertNull($this->send(static function (callable $emit): void {
            $emit('abc');
            $emit("de\n");
        }));
        self::assertSame("abcde\n", $this->body);
        self::assertSame(200, $this->status);
        self::assertSame(['Content-Type: application/zip', 'Content-Disposition: attachment; filename="tower.zip"', 'Content-Length: 6', 'X-Accel-Buffering: no'], $this->headers);
    }

    public function testStorageThatFailsBeforeTheFirstByteIsExplained(): void
    {
        self::assertNotNull($this->send(static function (): void {
            throw new RuntimeException('Could not reach the storage provider.');
        }));
        self::assertSame(500, $this->status);
        self::assertSame(['Content-Type: text/plain; charset=utf-8'], $this->headers, 'no size or file name is promised');
        self::assertStringContainsString('Could not reach the storage provider.', $this->body);
    }

    public function testARequestThatMakesNoSenseIsRefused(): void
    {
        $this->send(static fn () => null, new InvalidArgumentException('Choose a backup.'));
        self::assertSame(400, $this->status);
        self::assertStringContainsString('Choose a backup.', $this->body);
    }

    public function testAFailurePartWayAddsNothingToTheFile(): void
    {
        self::assertNotNull($this->send(static function (callable $emit): void {
            $emit('abc');
            throw new RuntimeException('gone');
        }));
        self::assertSame('abc', $this->body, 'shorter than promised, so the browser reports a failed download');
    }
}
