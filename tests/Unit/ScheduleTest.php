<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use Lifeboat\Config;
use Lifeboat\Schedule;
use Lifeboat\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase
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

    /**
     * @param array<string,mixed> $schedule
     * @return array<string,mixed>
     */
    private function config(array $schedule, bool $setup = true): array
    {
        return ['setupComplete' => $setup, 'schedule' => $schedule + Config::defaults()['schedule']] + Config::defaults();
    }

    public function testDailyCronLine(): void
    {
        $cron = $this->env->app->schedule->cron($this->config(['time' => '03:05']));
        self::assertStringContainsString("5 3 * * * {$this->env->paths->pluginDir}/bin/lifeboat-worker backup --trigger schedule", $cron);
        self::assertStringContainsString('lifeboat-worker watchdog', $cron);
    }

    public function testWeeklyCronLineUsesTheWeekday(): void
    {
        $cron = $this->env->app->schedule->cron($this->config(['frequency' => 'weekly', 'weekday' => 6, 'time' => '23:30']));
        self::assertStringContainsString('30 23 * * 6 ', $cron);
    }

    public function testNoJobsBeforeSetupOrWhenDisabled(): void
    {
        $before = $this->env->app->schedule->cron($this->config([], false));
        self::assertStringNotContainsString('backup', $before);
        self::assertStringNotContainsString('watchdog', $before);
        self::assertStringContainsString('recover', $before, 'a first restore on a new server can be interrupted too');
        $disabled = $this->env->app->schedule->cron($this->config(['enabled' => false]));
        self::assertStringNotContainsString('backup --trigger', $disabled);
        self::assertStringContainsString('watchdog', $disabled);
    }

    public function testApplyWritesTheCronFile(): void
    {
        $this->env->app->schedule->apply($this->config(['time' => '04:00']));
        self::assertStringContainsString('0 4 * * *', (string) file_get_contents($this->env->paths->cronFile()));
    }

    public function testNextRunIsLaterTodayOrTomorrow(): void
    {
        $noon = (int) mktime(12, 0, 0, 6, 10, 2026);
        self::assertSame(mktime(15, 0, 0, 6, 10, 2026), Schedule::next($this->config(['time' => '15:00']), $noon));
        self::assertSame(mktime(3, 0, 0, 6, 11, 2026), Schedule::next($this->config(['time' => '03:00']), $noon));
    }

    public function testNextWeeklyRunLandsOnTheChosenDay(): void
    {
        $wednesday = (int) mktime(12, 0, 0, 6, 10, 2026);
        $next = Schedule::next($this->config(['frequency' => 'weekly', 'weekday' => 0, 'time' => '03:00']), $wednesday);
        self::assertSame('Sunday 03:00', date('l H:i', (int) $next));
        self::assertNull(Schedule::next($this->config(['enabled' => false]), $wednesday));
    }
}
