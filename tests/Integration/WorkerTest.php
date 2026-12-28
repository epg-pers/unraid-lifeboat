<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use Lifeboat\Api;
use Lifeboat\App;
use Lifeboat\Files;
use Lifeboat\Journal;
use Lifeboat\Tests\Support\TestEnv;
use Lifeboat\Worker;
use PHPUnit\Framework\TestCase;

final class WorkerTest extends TestCase
{
    private TestEnv $env;

    protected function setUp(): void
    {
        if (TestEnv::restic() === '') {
            self::markTestSkipped('restic is not installed.');
        }
        $this->env = new TestEnv();
    }

    protected function tearDown(): void
    {
        if (isset($this->env)) {
            $this->env->cleanup();
        }
    }

    public function testStorageFiguresThatCannotBeSavedDoNotFailTheBackup(): void
    {
        $dir = $this->env->container('app', ['f' => 'x']);
        $this->env->config(['container:app' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);
        // A folder where the file should be: writing it fails.
        mkdir($this->env->paths->configDir . '/usage.json');

        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['backup', '--trigger', 'manual']));
        self::assertSame('success', $this->env->app->history->all()[0]['status']);
        self::assertSame([], $this->env->app->usage->all());
    }

    public function testAFailedBackupRecordsNoStorageFigure(): void
    {
        $this->env->config(['container:app' => ['enabled' => true, 'mode' => 'stop', 'paths' => ['/nonexistent/lifeboat-test']]]);
        (new Worker($this->env->app))->main(['backup', '--trigger', 'manual']);
        self::assertNotSame('success', $this->env->app->history->all()[0]['status']);
        self::assertSame([], $this->env->app->usage->all());
    }

    public function testABackupRunsRecordsHistoryAndFirstCleansUpAfterAKilledJob(): void
    {
        $dir = $this->env->container('app', ['f' => 'x']);
        $this->env->config(['container:app' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);
        $this->env->containers->add('orphan', [], false);
        (new Journal($this->env->paths))->stopped('orphan');

        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['backup', '--trigger', 'schedule']));
        self::assertSame('start orphan', $this->env->containers->calls[0] ?? '');
        self::assertSame('Lifeboat cleaned up after an interrupted job', $this->env->notifier->sent[0]['subject'] ?? '');
        self::assertSame('success', $this->env->app->history->all()[0]['status']);
        $usage = $this->env->app->usage->all();
        self::assertCount(1, $usage, 'what the backup takes up is noted for the storage chart');
        self::assertGreaterThan(0, $usage[0]['bytes']['local']);
        self::assertSame($usage, (new Api($this->env->app))->handle('bootstrap', [])['usage']);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
        self::assertFileDoesNotExist($this->env->paths->cancelFile());
    }

    public function testInstallingPutsTheScheduleBackFromTheSavedSettings(): void
    {
        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['schedule']));
        self::assertFileDoesNotExist($this->env->paths->cronFile(), 'nothing is scheduled before Lifeboat is set up');

        $this->env->config(['flash' => ['enabled' => true]]);
        @unlink($this->env->paths->cronFile()); // what removing the plugin does
        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['schedule']));
        self::assertStringContainsString('backup --trigger schedule', (string) file_get_contents($this->env->paths->cronFile()));

        file_put_contents($this->env->paths->configFile(), '{damaged');
        unlink($this->env->paths->cronFile());
        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['schedule']));
        self::assertFileDoesNotExist($this->env->paths->cronFile(), 'damaged settings are never acted on');
    }

    public function testASecondJobIsRefusedAndItsRequestIsDestroyed(): void
    {
        Files::ensureDir($this->env->paths->stateDir);
        $held = fopen($this->env->paths->lockFile(), 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));
        $request = $this->env->paths->stateDir . '/restore-request-test.json';
        Files::writeJson($request, ['password' => 'secret']);

        self::assertSame(Worker::EXIT_BUSY, (new Worker($this->env->app))->main(['restore', '--request', $request]));
        self::assertFileDoesNotExist($request);
        flock($held, LOCK_UN);
        fclose($held);
    }

    public function testRecoveryWithNothingToDoNeverTakesTheLock(): void
    {
        Files::ensureDir($this->env->paths->stateDir);
        $held = fopen($this->env->paths->lockFile(), 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));
        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['recover']));
        flock($held, LOCK_UN);
        fclose($held);
    }

    public function testRecoveryKeepsTryingAContainerThatWillNotStart(): void
    {
        $this->env->containers->add('stuck', [], false);
        $journal = new Journal($this->env->paths);
        $journal->stopped('stuck');
        $this->env->containers->failStart = true;
        self::assertSame([], $journal->recover($this->env->containers), 'no claim is made while it is still being retried');
        self::assertFalse($journal->isEmpty());
        $this->env->containers->failStart = false;
        self::assertCount(1, $journal->recover($this->env->containers));
        self::assertTrue($journal->isEmpty());
    }

    public function testRecoveryWaitsForADiskThatIsNotMounted(): void
    {
        $journal = new Journal($this->env->paths);
        $journal->restoring('db', false, [$this->env->root . '/not-mounted/db' => $this->env->root . '/not-mounted/db.lifeboat-previous-x'], []);
        self::assertSame([], $journal->recover($this->env->containers));
        self::assertFalse($journal->isEmpty(), 'the entry is kept until the disk is back');
    }

    public function testCancelStopsTheBackupEngineButNeverDocker(): void
    {
        $app = new App($this->env->paths, null, $this->env->containers, $this->env->vms, $this->env->notifier, 8, true);
        Files::ensureDir($this->env->paths->stateDir);
        touch($this->env->paths->cancelFile());
        self::assertSame(0, $app->runner->run(['sleep', '2'])->code, 'the runner used for Docker ignores Cancel');
        $dest = ['provider' => 'local', 'settings' => ['path' => $this->env->root . '/repo']];
        $this->expectExceptionMessage('Cancelled');
        $app->destinations->restic($dest, 'correct horse battery')->init();
    }
}
