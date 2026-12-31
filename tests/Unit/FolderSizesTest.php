<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use Lifeboat\FolderSizes;
use Lifeboat\System\ProcessRunner;
use Lifeboat\System\ProcResult;
use Lifeboat\System\Runner;
use Lifeboat\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

final class FolderSizesTest extends TestCase
{
    private TestEnv $env;
    /** @var list<list<string>> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->env = new TestEnv();
    }

    protected function tearDown(): void
    {
        $this->env->cleanup();
    }

    /**
     * @param array<string,ProcResult> $answers by folder
     */
    private function sizes(array $answers): FolderSizes
    {
        $runner = new class ($answers, $this->ran) implements Runner {
            /**
             * @param array<string,ProcResult> $answers
             * @param list<list<string>> $ran
             */
            public function __construct(private readonly array $answers, private array &$ran)
            {
            }

            public function run(array $argv, array $env = [], ?string $stdin = null, ?callable $onLine = null, int $timeout = 0, ?string $cwd = null, ?callable $onChunk = null): ProcResult
            {
                $this->ran[] = $argv;
                return $this->answers[(string) end($argv)] ?? new ProcResult(1, '', 'no such folder');
            }
        };
        return new FolderSizes($this->env->paths, $runner);
    }

    public function testAFolderIsQueuedMeasuredInTheBackgroundAndThenRemembered(): void
    {
        $a = $this->env->root . '/a';
        $b = $this->env->root . '/b';
        $slow = $this->env->root . '/slow';
        $odd = $this->env->root . '/odd';
        foreach ([$a, $b, $slow, $odd] as $dir) {
            mkdir($dir);
        }
        $gone = $this->env->root . '/gone';
        $sizes = $this->sizes([
            $a => new ProcResult(0, "1500\t$a\n", ''),
            // Some entries could not be read: the total is still printed.
            $b => new ProcResult(1, "42\t$b\n", 'du: cannot read directory'),
            $slow => new ProcResult(ProcessRunner::TIMED_OUT, '', ''),
            $odd => new ProcResult(0, 'nonsense', ''),
        ]);
        $now = time();

        self::assertSame([$a, $gone], $sizes->unknown([$a, $gone]));
        $first = $sizes->ask([$a, $b, $slow, $odd, $gone], $now);
        self::assertSame([$this->env->root . '/never'], $sizes->unknown([$a, $this->env->root . '/never']), 'only folders never asked about');
        self::assertTrue($first['queued']);
        self::assertSame(['state' => 'waiting', 'bytes' => null], $first['sizes'][$a]);
        self::assertSame([], $this->ran, 'asking never measures: that would hold up the page');
        self::assertFalse($sizes->ask([$a], $now + 5)['queued'], 'a folder already waiting does not start another worker');

        $sizes->measureWaiting();
        self::assertContains(['nice', '-n', '19', 'ionice', '-c', '3', 'du', '-sb', '--', $a], $this->ran);
        self::assertCount(4, $this->ran, 'a folder that no longer exists is not measured');

        $after = $sizes->ask([$a, $b, $slow, $odd, $gone], $now + 10);
        self::assertFalse($after['queued']);
        self::assertSame(['state' => 'done', 'bytes' => 1500], $after['sizes'][$a]);
        self::assertSame(['state' => 'done', 'bytes' => 42], $after['sizes'][$b]);
        self::assertSame(['state' => 'slow', 'bytes' => null], $after['sizes'][$slow]);
        self::assertSame(['state' => 'failed', 'bytes' => null], $after['sizes'][$odd]);
        self::assertSame(['state' => 'missing', 'bytes' => null], $after['sizes'][$gone]);

        $sizes->measureWaiting();
        self::assertCount(4, $this->ran, 'nothing waiting, nothing measured');
    }

    public function testAnAnswerGoesStaleAfterADayAndAStuckFolderIsAskedForAgain(): void
    {
        $a = $this->env->root . '/a';
        mkdir($a);
        $sizes = $this->sizes([$a => new ProcResult(0, "7\t$a\n", '')]);
        $now = time();

        $sizes->ask([$a], $now - FolderSizes::WAITING - 1);
        self::assertTrue($sizes->ask([$a], $now)['queued'], 'its worker must have died');

        $sizes->measureWaiting();
        self::assertSame('done', $sizes->ask([$a], time() + FolderSizes::FRESH - 60)['sizes'][$a]['state']);
        $stale = $sizes->ask([$a], time() + FolderSizes::FRESH + 60);
        self::assertTrue($stale['queued']);
        self::assertSame(['state' => 'waiting', 'bytes' => 7], $stale['sizes'][$a], 'the old figure stays on show while a new one is worked out');
    }
}
