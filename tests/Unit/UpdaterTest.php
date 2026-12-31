<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use Lifeboat\Api;
use Lifeboat\Files;
use Lifeboat\System\ProcResult;
use Lifeboat\System\Runner;
use Lifeboat\Tests\Support\TestEnv;
use Lifeboat\Updater;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class UpdaterTest extends TestCase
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

    private function updater(string $published, bool $online = true): Updater
    {
        $runner = new class ($published, $online, $this->ran) implements Runner {
            /**
             * @param list<list<string>> $ran
             */
            public function __construct(private readonly string $published, private readonly bool $online, private array &$ran)
            {
            }

            public function run(array $argv, array $env = [], ?string $stdin = null, ?callable $onLine = null, int $timeout = 0, ?string $cwd = null, ?callable $onChunk = null): ProcResult
            {
                $this->ran[] = $argv;
                if ($argv[1] === 'check') {
                    return new ProcResult($this->online ? 0 : 1, '', '');
                }
                return new ProcResult(0, $this->published . "\n", '');
            }
        };
        return new Updater($this->env->paths, $runner, '/tmp/plugins');
    }

    public function testVersionsCompareAsDatesWithALetter(): void
    {
        self::assertTrue(Updater::newer('2026.12.28a', '2026.12.28'));
        self::assertTrue(Updater::newer('2026.12.29', '2026.12.28c'));
        self::assertTrue(Updater::newer('2027.01.02', '2026.12.28c'));
        self::assertFalse(Updater::newer('2026.12.28', '2026.12.28'));
        self::assertFalse(Updater::newer('2026.12.27', '2026.12.28'));
        self::assertFalse(Updater::newer('', '2026.12.28'));
        self::assertFalse(Updater::newer('2099.01.01', 'dev'), 'a development build is never replaced');
    }

    public function testFindsANewerVersionAndRemembersItWithoutAskingAgain(): void
    {
        $current = $this->env->paths->version();
        $found = $this->updater('2099.01.01')->check(false, 1800000000);
        self::assertTrue($found['available'], "newer than $current");
        self::assertSame('2099.01.01', $found['latest']);
        self::assertSame([[Updater::BIN, 'check', 'lifeboat.plg'], [Updater::BIN, 'version', '/tmp/plugins/lifeboat.plg']], $this->ran);

        $this->ran = [];
        self::assertSame('2099.01.01', $this->updater('2099.02.02')->check(false, 1800000100)['latest'], 'asked again only after some hours');
        self::assertSame([], $this->ran);
        self::assertSame('2099.02.02', $this->updater('2099.02.02')->check(true, 1800000100)['latest'], 'unless asked to');
        self::assertSame('2099.02.02', $this->updater('x')->known()['latest'], 'and known() never goes online');
    }

    public function testAnOfflineOrOddAnswerMeansNoUpdate(): void
    {
        self::assertFalse($this->updater('2099.01.01', false)->check(true, 1800000000)['available']);
        self::assertFalse($this->updater('<script>alert(1)</script>')->check(true, 1800000000)['available']);
        self::assertSame('', $this->updater('2099; rm -rf /')->check(true, 1800000000)['latest']);
    }

    public function testAFailedCheckDoesNotForgetAnUpdateAlreadyFound(): void
    {
        $this->updater('2099.01.01')->check(true, 1800000000);
        $after = $this->updater('2099.01.01', false)->check(true, 1800000100);
        self::assertSame('2099.01.01', $after['latest']);
        self::assertSame(1800000100, $after['checked']);
        self::assertFalse($after['ok'], 'but it says that the last check got no answer');
        Files::writeJson($this->env->paths->stateDir . '/update.json', ['latest' => '2099.01.01', 'checked' => 1800000000]);
        self::assertTrue($this->updater('2099.01.01')->known()['ok'], 'an answer remembered by an older version counts as an answer');
        self::assertTrue($this->updater('2099.01.01')->check(true, 1800000200)['ok']);
    }

    public function testUpdatingRunsThePluginManagerUnlessAJobHoldsTheLock(): void
    {
        $this->updater('2099.01.01')->check(true, 1800000000);
        $launched = [];
        $api = new Api($this->env->app, static function (array $args) use (&$launched): void {
            $launched[] = $args;
        });
        Files::ensureDir($this->env->paths->stateDir);
        $lock = fopen($this->env->paths->lockFile(), 'c');
        self::assertNotFalse($lock);
        flock($lock, LOCK_EX);
        try {
            $api->handle('update', []);
            self::fail('a running job must block the update');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('is running', $e->getMessage());
        }
        self::assertSame([], $launched);
        flock($lock, LOCK_UN);
        fclose($lock);

        self::assertSame(['started' => true], $api->handle('update', []));
        self::assertSame([[Updater::BIN, 'update', 'lifeboat.plg']], $launched);
    }

    public function testUpdatingIsRefusedWhenThereIsNothingNewerOrAJobIsRunning(): void
    {
        $launched = [];
        $api = new Api($this->env->app, static function (array $args) use (&$launched): void {
            $launched[] = $args;
        });
        try {
            $api->handle('update', []);
            self::fail('there is nothing to update to');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('up to date', $e->getMessage());
        }
        self::assertSame([], $launched);
        self::assertArrayHasKey('available', $api->handle('bootstrap', [])['update']);
    }
}
