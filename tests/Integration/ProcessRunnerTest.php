<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use Lifeboat\System\ProcessRunner;
use PHPUnit\Framework\TestCase;

final class ProcessRunnerTest extends TestCase
{
    public function testReturnsOutputAndExitCode(): void
    {
        $result = (new ProcessRunner())->run(['sh', '-c', 'echo out; echo err >&2; exit 3']);
        self::assertSame(3, $result->code);
        self::assertSame("out\n", $result->stdout);
        self::assertSame("err\n", $result->stderr);
    }

    public function testPassesStandardInputAndEnvironment(): void
    {
        $result = (new ProcessRunner())->run(['sh', '-c', 'cat; printf %s "$LIFEBOAT_TEST"'], ['LIFEBOAT_TEST' => 'env'], 'stdin ');
        self::assertSame('stdin env', $result->stdout);
    }

    public function testStreamedOutputIsNotKeptInMemory(): void
    {
        $lines = 0;
        $result = (new ProcessRunner())->run(['sh', '-c', 'i=0; while [ $i -lt 20000 ]; do echo "line $i with some padding to make it longer"; i=$((i+1)); done'], [], null, function () use (&$lines): void {
            $lines++;
        });
        self::assertSame(0, $result->code);
        self::assertSame(20000, $lines);
        self::assertSame('', $result->stdout);
    }

    public function testStopsAProcessWhenCancelled(): void
    {
        $started = microtime(true);
        $result = (new ProcessRunner(static fn (): bool => true))->run(['sleep', '30']);
        self::assertSame(ProcessRunner::CANCELLED, $result->code);
        self::assertLessThan(10, microtime(true) - $started);
    }

    public function testARunnerWithoutAStopCheckIsNeverCancelled(): void
    {
        self::assertSame(0, (new ProcessRunner())->run(['sleep', '1'])->code);
    }

    public function testStopsAProcessThatTakesTooLong(): void
    {
        $started = microtime(true);
        $result = (new ProcessRunner())->run(['sleep', '30'], [], null, null, 1);
        self::assertSame(ProcessRunner::TIMED_OUT, $result->code);
        self::assertLessThan(10, microtime(true) - $started);
    }
}
