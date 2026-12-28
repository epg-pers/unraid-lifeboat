<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use Lifeboat\BackupJob;
use Lifeboat\Files;
use Lifeboat\JobState;
use Lifeboat\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

final class MaintenanceTest extends TestCase
{
    private TestEnv $env;
    /** @var array<string,mixed> */
    private array $config;

    protected function setUp(): void
    {
        if (TestEnv::restic() === '') {
            self::markTestSkipped('restic is not installed.');
        }
        $this->env = new TestEnv();
        $dir = $this->env->container('app', ['f' => 'content']);
        $this->config = $this->env->config(['container:app' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
    }

    protected function tearDown(): void
    {
        if (isset($this->env)) {
            $this->env->cleanup();
        }
    }

    private function backup(): void
    {
        $id = JobState::newId('backup');
        $job = new BackupJob($this->env->paths, $this->env->app->destinations, $this->env->containers, new JobState($this->env->paths, 'backup', $id), static fn (): bool => false);
        $run = $job->run($this->config, $id, 'schedule');
        $this->env->app->history->add($run);
    }

    public function testDueChecksRunOnceAndAreRecorded(): void
    {
        $this->backup();
        $state = new JobState($this->env->paths, 'backup', 'x');
        $now = time();
        $report = $this->env->app->maintenance->runDue($this->config, $state, $now);
        self::assertSame(['Integrity check passed.', 'Test restore of container:app from Local succeeded.'], $report);
        self::assertSame([], $this->env->app->maintenance->runDue($this->config, $state, $now + 3600), 'not due again an hour later');
        self::assertCount(1, $this->env->app->maintenance->runDue($this->config, $state, $now + 8 * 86400), 'weekly check is due again');
        self::assertDirectoryDoesNotExist($this->env->paths->scratchDir . '/test-restore');
        self::assertSame([], $this->env->notifier->sent);
    }

    public function testDamagedRepositoryRaisesAnAlert(): void
    {
        $this->backup();
        foreach (glob($this->env->root . '/repo/data/*/*') ?: [] as $pack) {
            chmod($pack, 0600);
            file_put_contents($pack, 'damaged');
        }
        Files::removeTree($this->env->paths->cacheDir());
        $report = $this->env->app->maintenance->runDue($this->config, new JobState($this->env->paths, 'backup', 'y'), time());
        self::assertStringContainsString('FAILED', $report[0]);
        self::assertSame('alert', $this->env->notifier->sent[0]['level']);
    }

    public function testWatchdogWarnsOnlyWhenBackupsAreStale(): void
    {
        self::assertTrue($this->env->app->maintenance->watchdog($this->config, time()), 'no backup yet');
        $this->backup();
        $this->env->notifier->sent = [];
        self::assertFalse($this->env->app->maintenance->watchdog($this->config, time()));
        self::assertTrue($this->env->app->maintenance->watchdog($this->config, time() + 4 * 86400));
        self::assertSame(['Backups have stopped'], array_column($this->env->notifier->sent, 'subject'));
        $off = $this->config;
        $off['notify']['staleDays'] = 0;
        self::assertFalse($this->env->app->maintenance->watchdog($off, time() + 400 * 86400));
    }
}
