<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use Lifeboat\Tests\Support\TestEnv;
use Lifeboat\Usage;
use PHPUnit\Framework\TestCase;

final class UsageTest extends TestCase
{
    private TestEnv $env;

    protected function setUp(): void
    {
        $this->env = new TestEnv();
    }

    protected function tearDown(): void
    {
        $this->env->cleanup();
    }

    public function testKeepsOnePointADayAndRemembersADestinationNotMeasuredThisTime(): void
    {
        $usage = new Usage($this->env->paths);
        self::assertSame([], $usage->all());
        $morning = mktime(3, 0, 0, 1, 10, 2027);
        $usage->record($morning, ['r2' => 100, 'usb' => 40]);
        $usage->record($morning + 3600 * 6, ['r2' => 130]);
        $usage->record($morning + 86400, ['r2' => 150, 'usb' => 45]);
        self::assertSame([
            ['t' => $morning + 3600 * 6, 'bytes' => ['r2' => 130, 'usb' => 40]],
            ['t' => $morning + 86400, 'bytes' => ['r2' => 150, 'usb' => 45]],
        ], $usage->all());

        $usage->record($morning + 2 * 86400, []);
        self::assertCount(2, $usage->all(), 'a run that measured nothing adds nothing');
    }

    public function testOldPointsFallAwayAndADamagedFileIsNotFatal(): void
    {
        $usage = new Usage($this->env->paths);
        for ($day = 0; $day < 410; $day++) {
            $usage->record(1_800_000_000 + $day * 86400, ['r2' => $day]);
        }
        $points = $usage->all();
        self::assertCount(400, $points);
        self::assertSame(409, end($points)['bytes']['r2']);
        self::assertSame(10, $points[0]['bytes']['r2']);

        file_put_contents($this->env->paths->configDir . '/usage.json', '{"not":"a list"');
        self::assertSame([], $usage->all());
        $usage->record(1_900_000_000, ['r2' => 5]);
        self::assertCount(1, $usage->all());
    }
}
