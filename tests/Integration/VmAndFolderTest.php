<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use Lifeboat\BackupJob;
use Lifeboat\Files;
use Lifeboat\JobState;
use Lifeboat\Journal;
use Lifeboat\Manifest;
use Lifeboat\Restic;
use Lifeboat\RestoreJob;
use Lifeboat\Tests\Support\TestEnv;
use Lifeboat\VmSnapshots;
use Lifeboat\Worker;
use PHPUnit\Framework\TestCase;

/**
 * Virtual machine disks and extra folders, against a real restic repository and a pretend libvirt.
 */
final class VmAndFolderTest extends TestCase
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

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private function backup(array $config): array
    {
        $id = JobState::newId('backup');
        $state = new JobState($this->env->paths, 'backup', $id);
        $job = new BackupJob($this->env->paths, $this->env->app->destinations, $this->env->containers, $state, fn (): bool => $this->env->app->cancelled(), $this->env->vms);
        return $job->run($config, $id, 'manual');
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private function manifest(array $config): array
    {
        $restic = $this->env->app->destinations->restic($config['destinations'][0], (string) $config['password']);
        $manifests = $restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)]);
        return Manifest::parse($restic->dump(end($manifests)['id'], '/' . Manifest::FILENAME), $this->env->paths->mountRoot);
    }

    /**
     * @param array<string,mixed> $config
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function restore(array $config, array $request): array
    {
        $restic = $this->env->app->destinations->restic($config['destinations'][0], (string) $config['password']);
        $id = JobState::newId('restore');
        $state = new JobState($this->env->paths, 'restore', $id);
        $job = new RestoreJob($this->env->paths, $this->env->containers, $this->env->vms, $state, fn (): bool => $this->env->app->cancelled());
        return $job->run($restic, $this->manifest($config), $request, $id);
    }

    private function snapshots(): VmSnapshots
    {
        return new VmSnapshots($this->env->vms, new Journal($this->env->paths), static function (string $line): void {
        });
    }

    public function testARunningMachineIsCopiedFromASnapshotAndNeverStopped(): void
    {
        $vm = $this->env->machine('ha', 'disk v1');
        $overlay = $vm['disk'] . VmSnapshots::SUFFIX;
        $config = $this->env->config(['vm:ha' => ['enabled' => true]]);
        $sawOverlay = false;
        $journalled = false;
        $this->env->runner->onRun = function (array $argv) use ($vm, $overlay, &$sawOverlay, &$journalled): void {
            if (in_array('backup', $argv, true) && in_array($vm['disk'], $argv, true)) {
                $sawOverlay = is_file($overlay);
                $journalled = !(new Journal($this->env->paths))->isEmpty();
                file_put_contents($overlay, ' +written during the backup', FILE_APPEND); // the machine keeps working
            }
        };

        $run = $this->backup($config);
        self::assertSame('success', $run['status'], $run['message']);
        self::assertSame('', $run['items'][0]['message']);
        self::assertTrue($sawOverlay, 'the disk is copied while writes go to the overlay');
        self::assertTrue($journalled, 'the snapshot is in the journal while it exists');
        self::assertSame(['snapshot ha quiesced', 'merge ha hdc'], $this->env->vms->calls);
        self::assertTrue($this->env->vms->machines['ha']['running']);
        self::assertSame($vm['disk'], $this->env->vms->machines['ha']['disks']['hdc']);
        self::assertSame('disk v1 +written during the backup', file_get_contents($vm['disk']), 'nothing written during the backup is lost');
        self::assertFileDoesNotExist($overlay);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());

        $item = $this->manifest($config)['items'][0];
        self::assertSame('vm', $item['type']);
        self::assertSame('vm:ha', $item['id']);
        self::assertSame([$vm['disk'], $vm['nvram']], $item['paths']);
        self::assertStringContainsString('<name>ha</name>', $item['vm']['xml']);
        self::assertTrue($item['vm']['running']);
        self::assertStringNotContainsString('<domain>', (string) json_encode($run), 'the definition stays out of the history');

        // Restoring brings back the disk as it was at the moment of the snapshot.
        file_put_contents($vm['disk'], 'ruined');
        unlink($vm['nvram']);
        $this->env->vms->calls = [];
        $result = $this->restore($config, ['items' => ['vm:ha'], 'keepPrevious' => false]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame('disk v1', file_get_contents($vm['disk']));
        self::assertSame('nvram of ha', file_get_contents($vm['nvram']));
        self::assertSame(['stop ha', 'start ha'], $this->env->vms->calls);
        self::assertSame([], glob($vm['disk'] . '.lifeboat-previous-*') ?: []);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testAMachineThatIsOffIsCopiedWithoutASnapshot(): void
    {
        $vm = $this->env->machine('idle', 'cold disk', false);
        $run = $this->backup($this->env->config(['vm:idle' => ['enabled' => true]]));
        self::assertSame('success', $run['status'], $run['message']);
        self::assertSame([], $this->env->vms->calls);
        self::assertFalse($this->env->vms->machines['idle']['running']);
        self::assertFileDoesNotExist($vm['disk'] . VmSnapshots::SUFFIX);
    }

    public function testWithoutAGuestAgentTheCopyIsStillTakenAndSaysSo(): void
    {
        $this->env->machine('plain', 'disk', true, false);
        $run = $this->backup($this->env->config(['vm:plain' => ['enabled' => true]]));
        self::assertSame('success', $run['status'], 'a machine without the agent must not raise an alert every night');
        self::assertStringContainsString('guest agent', $run['items'][0]['message']);
        self::assertSame(['snapshot plain', 'merge plain hdc'], $this->env->vms->calls);
    }

    public function testFallsBackWhenFilesystemsCannotBePaused(): void
    {
        $this->env->machine('busy', 'disk');
        $this->env->vms->failQuiesce = true;
        $run = $this->backup($this->env->config(['vm:busy' => ['enabled' => true]]));
        self::assertSame('success', $run['status'], $run['message']);
        self::assertSame(['snapshot busy quiesced', 'snapshot busy', 'merge busy hdc'], $this->env->vms->calls);
        self::assertStringContainsString('could not be paused', $run['items'][0]['message']);
    }

    public function testAFailedSnapshotFailsOnlyThatMachineAndLeavesNothingBehind(): void
    {
        $vm = $this->env->machine('stuck', 'disk');
        $dir = $this->env->container('app', ['f' => 'x']);
        $this->env->vms->failSnapshot = true;
        $run = $this->backup($this->env->config(['vm:stuck' => ['enabled' => true], 'container:app' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]));
        self::assertSame('warning', $run['status']);
        self::assertSame('failed', $run['items'][0]['status']);
        self::assertStringContainsString('simulated snapshot failure', $run['items'][0]['message']);
        self::assertSame('success', $run['items'][1]['status']);
        self::assertFileDoesNotExist($vm['disk'] . VmSnapshots::SUFFIX);
        self::assertSame($vm['disk'], $this->env->vms->machines['stuck']['disks']['hdc']);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testASnapshotThatCannotBeMergedIsReportedAndMergedLater(): void
    {
        $vm = $this->env->machine('ha', 'disk');
        $overlay = $vm['disk'] . VmSnapshots::SUFFIX;
        $this->env->vms->failMerge = true;
        $run = $this->backup($this->env->config(['vm:ha' => ['enabled' => true]]));
        self::assertSame('warning', $run['status']);
        self::assertTrue($run['items'][0]['snapshotStuck']);
        self::assertStringContainsString('do not delete', $run['items'][0]['message']);
        self::assertNotSame([], $run['items'][0]['snapshots'], 'the copy itself was saved');
        self::assertFileExists($overlay);
        self::assertFalse((new Journal($this->env->paths))->isEmpty());

        // Still failing: said once, then retried quietly.
        self::assertCount(1, $this->snapshots()->recover());
        self::assertSame([], $this->snapshots()->recover());
        self::assertFileExists($overlay);

        $this->env->vms->failMerge = false;
        self::assertSame(['The snapshot of ha left by an interrupted backup was merged.'], $this->snapshots()->recover());
        self::assertFileDoesNotExist($overlay);
        self::assertSame($vm['disk'], $this->env->vms->machines['ha']['disks']['hdc']);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testASnapshotLeftByAKilledBackupIsMergedByTheRecoveryPass(): void
    {
        $vm = $this->env->machine('ha', 'disk');
        $overlay = $vm['disk'] . VmSnapshots::SUFFIX;
        (new Journal($this->env->paths))->vmFrozen('ha', ['hdc' => ['overlay' => $overlay, 'base' => $vm['disk']]]);
        $this->env->vms->snapshot('ha', ['hdc' => $overlay], false);
        file_put_contents($overlay, ' +later');
        $this->env->vms->calls = [];

        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['recover']));
        self::assertSame(['merge ha hdc'], $this->env->vms->calls);
        self::assertSame('disk +later', file_get_contents($vm['disk']));
        self::assertFileDoesNotExist($overlay);
        self::assertStringContainsString('snapshot of ha', $this->env->notifier->sent[0]['message'] ?? '');
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testASnapshotStillInUseAfterARebootIsMergedByTheNextBackup(): void
    {
        $vm = $this->env->machine('ha', 'disk');
        $overlay = $vm['disk'] . VmSnapshots::SUFFIX;
        // The journal is gone, as after a reboot, but the machine still runs on the overlay.
        $this->env->vms->snapshot('ha', ['hdc' => $overlay], false);
        file_put_contents($overlay, ' +since');
        $this->env->vms->calls = [];

        $config = $this->env->config(['vm:ha' => ['enabled' => true]]);
        $run = $this->backup($config);
        self::assertSame('success', $run['status'], $run['message']);
        self::assertSame(['merge ha hdc', 'snapshot ha quiesced', 'merge ha hdc'], $this->env->vms->calls);
        self::assertSame('disk +since', file_get_contents($vm['disk']));
        self::assertFileDoesNotExist($overlay);
        self::assertSame([$vm['disk'], $vm['nvram']], $this->manifest($config)['items'][0]['paths']);
    }

    public function testAMachineShutDownOnASnapshotIsBackedUpWholeWithAWarning(): void
    {
        $vm = $this->env->machine('ha', 'disk');
        $overlay = $vm['disk'] . VmSnapshots::SUFFIX;
        $this->env->vms->snapshot('ha', ['hdc' => $overlay], false);
        file_put_contents($overlay, 'newer blocks');
        $this->env->vms->machines['ha']['running'] = false;
        $this->env->vms->calls = [];

        $config = $this->env->config(['vm:ha' => ['enabled' => true]]);
        $run = $this->backup($config);
        self::assertSame('warning', $run['status']);
        self::assertSame([], $this->env->vms->calls, 'nothing can be merged while it is off');
        self::assertSame([$overlay, $vm['disk'], $vm['nvram']], $this->manifest($config)['items'][0]['paths'], 'both halves of the disk are saved');
        self::assertFileExists($overlay);
    }

    public function testACopyOfAMachineStartedMeanwhileIsThrownAway(): void
    {
        $vm = $this->env->machine('late', 'disk', false);
        $dir = $this->env->container('app', ['f' => 'x']);
        $this->env->runner->onRun = function (array $argv) use ($vm): void {
            if (in_array('backup', $argv, true) && in_array($vm['disk'], $argv, true)) {
                $this->env->vms->machines['late']['running'] = true;
            }
        };
        $config = $this->env->config(['vm:late' => ['enabled' => true], 'container:app' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $run = $this->backup($config);
        self::assertSame('warning', $run['status']);
        self::assertSame('failed', $run['items'][0]['status']);
        self::assertStringContainsString('started while it was being copied', $run['items'][0]['message']);
        self::assertSame(['container:app'], array_column($this->manifest($config)['items'], 'id'), 'a disk that changed underneath its copy is not offered for restore');
    }

    public function testASnapshotTakenOnTopOfOursIsNeverPulledOutFromUnderIt(): void
    {
        $vm = $this->env->machine('ha', 'disk');
        $overlay = $vm['disk'] . VmSnapshots::SUFFIX;
        $userSnapshot = $vm['disk'] . '.user-snapshot';
        $this->env->runner->onRun = function (array $argv) use ($vm, $userSnapshot): void {
            if (in_array('backup', $argv, true) && in_array($vm['disk'], $argv, true)) {
                // The user presses "snapshot" in Unraid while the upload is running.
                $this->env->vms->snapshot('ha', ['hdc' => $userSnapshot], false);
            }
        };
        $run = $this->backup($this->env->config(['vm:ha' => ['enabled' => true]]));
        self::assertSame('warning', $run['status']);
        self::assertStringContainsString('left in place', $run['items'][0]['message']);
        self::assertFileExists($overlay, 'the machine\'s disk now depends on this file');
        self::assertSame($userSnapshot, $this->env->vms->machines['ha']['disks']['hdc']);
        self::assertNotContains('merge ha hdc', $this->env->vms->calls);
        self::assertTrue((new Journal($this->env->paths))->isEmpty(), 'there is nothing left for Lifeboat to do');

        // Restoring the older disk under the newer snapshot would destroy the machine, so it is refused.
        $this->env->vms->calls = [];
        $result = $this->restore($this->env->app->config->load(), ['items' => ['vm:ha']]);
        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('its disks have changed', $result['items'][0]['message']);
        self::assertSame([], $this->env->vms->calls, 'the machine is not even stopped');
        self::assertSame('disk', file_get_contents($vm['disk']));
    }

    public function testEveryDiskOfAMachineIsSnapshottedTogetherAndMerged(): void
    {
        $vm = $this->env->machine('two', 'system');
        $second = dirname($vm['disk']) . '/vdisk2.qcow2';
        file_put_contents($second, 'data');
        $this->env->vms->machines['two']['disks']['hdd'] = $second;
        $this->env->vms->formats[$second] = 'qcow2';
        $config = $this->env->config(['vm:two' => ['enabled' => true]]);
        $run = $this->backup($config);
        self::assertSame('success', $run['status'], $run['message']);
        self::assertSame(['snapshot two quiesced', 'merge two hdc', 'merge two hdd'], $this->env->vms->calls);
        self::assertSame([$vm['disk'], $second, $vm['nvram']], $this->manifest($config)['items'][0]['paths']);
        self::assertSame(['hdc' => $vm['disk'], 'hdd' => $second], $this->env->vms->machines['two']['disks']);
        self::assertSame([], glob(dirname($vm['disk']) . '/*' . VmSnapshots::SUFFIX) ?: []);
        self::assertContains([$vm['disk'], 'raw'], $this->env->vms->chainCalls, 'the format comes from the definition');
        self::assertContains([$second, 'qcow2'], $this->env->vms->chainCalls);
    }

    public function testAMachineShutDownDuringItsCopyIsMergedOnceItRunsAgain(): void
    {
        $vm = $this->env->machine('ha', 'disk');
        $overlay = $vm['disk'] . VmSnapshots::SUFFIX;
        $this->env->runner->onRun = function (array $argv) use ($vm, $overlay): void {
            if (in_array('backup', $argv, true) && in_array($vm['disk'], $argv, true)) {
                file_put_contents($overlay, ' +last words', FILE_APPEND);
                $this->env->vms->machines['ha']['running'] = false;
            }
        };
        $run = $this->backup($this->env->config(['vm:ha' => ['enabled' => true]]));
        $this->env->runner->onRun = null;
        self::assertSame('warning', $run['status']);
        self::assertStringContainsString('shut down during its backup', $run['items'][0]['message']);
        self::assertFileExists($overlay);
        self::assertFalse((new Journal($this->env->paths))->isEmpty(), 'it is remembered until it can be merged');

        self::assertSame([], $this->snapshots()->recover(), 'nothing can be done while it is off');
        self::assertFileExists($overlay);
        $this->env->vms->machines['ha']['running'] = true;
        self::assertCount(1, $this->snapshots()->recover());
        self::assertSame('disk +last words', file_get_contents($vm['disk']));
        self::assertFileDoesNotExist($overlay);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testASnapshotFileAnotherMachineDependsOnIsNotDeleted(): void
    {
        // Two definitions share one disk. The first was shut down while still on Lifeboat's overlay.
        $vm = $this->env->machine('gpu', 'disk', false);
        $overlay = $vm['disk'] . VmSnapshots::SUFFIX;
        file_put_contents($overlay, 'writes of the first machine');
        $this->env->vms->backing[$overlay] = $vm['disk'];
        $this->env->vms->machines['gpu']['disks']['hdc'] = $overlay;
        $this->env->vms->add('vnc', ['hdc' => $vm['disk']], true);

        $run = $this->backup($this->env->config(['vm:vnc' => ['enabled' => true]]));
        self::assertSame('failed', $run['items'][0]['status']);
        self::assertStringContainsString('in use by another virtual machine', $run['items'][0]['message']);
        self::assertSame('writes of the first machine', file_get_contents($overlay));
    }

    public function testDisksUsedByAnotherRunningMachineAreNotReplaced(): void
    {
        $vm = $this->env->machine('gpu', 'v1', false);
        $config = $this->env->config(['vm:gpu' => ['enabled' => true]]);
        self::assertSame('success', $this->backup($config)['status']);
        $this->env->vms->add('vnc', ['hdc' => $vm['disk']], true);
        file_put_contents($vm['disk'], 'v2');

        $result = $this->restore($config, ['items' => ['vm:gpu']]);
        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('running machine vnc uses the same disk files', $result['items'][0]['message']);
        self::assertSame('v2', file_get_contents($vm['disk']));
    }

    public function testNothingIsReplacedWhenTheMachinesCannotBeListed(): void
    {
        $vm = $this->env->machine('ha', 'v1');
        $config = $this->env->config(['vm:ha' => ['enabled' => true]]);
        self::assertSame('success', $this->backup($config)['status']);
        file_put_contents($vm['disk'], 'v2');
        $this->env->vms->calls = [];

        // Not answering must never be read as "this machine does not exist here".
        $this->env->vms->down = true;
        $result = $this->restore($config, ['items' => ['vm:ha']]);
        self::assertSame('failed', $result['status']);
        self::assertSame('v2', file_get_contents($vm['disk']));
        self::assertSame([], $this->env->vms->calls);
        self::assertSame([], array_filter($this->env->app->inventory->items()['items'], static fn (array $i): bool => $i['type'] === 'vm'));

        $run = $this->backup($config);
        self::assertSame('failed', $run['items'][0]['status']);
        self::assertSame('v2', file_get_contents($vm['disk']));
    }

    public function testAMachineWithPartOfItsDiskMissingIsNotSavedAsIfWhole(): void
    {
        $vm = $this->env->machine('ha', 'top', false);
        $base = $vm['disk'] . '.base';
        file_put_contents($base, 'base');
        $this->env->vms->backing[$vm['disk']] = $base;
        $this->env->runner->onRun = null;
        $config = $this->env->config(['vm:ha' => ['enabled' => true]]);
        self::assertSame([$vm['disk'], $base, $vm['nvram']], (function () use ($config): array {
            $this->backup($config);
            return $this->manifest($config)['items'][0]['paths'];
        })(), 'a disk made of several images is saved with all of them');
    }

    public function testAMachineThatNoLongerExistsFails(): void
    {
        $run = $this->backup($this->env->config(['vm:gone' => ['enabled' => true]]));
        self::assertSame('failed', $run['status']);
        self::assertStringContainsString('no longer exists', $run['items'][0]['message']);
    }

    public function testPassedThroughDisksAreMentionedNotBackedUp(): void
    {
        $vm = $this->env->machine('nas', 'disk');
        $this->env->vms->machines['nas']['passthrough'] = 1;
        $config = $this->env->config(['vm:nas' => ['enabled' => true]]);
        $run = $this->backup($config);
        self::assertSame('success', $run['status'], $run['message']);
        self::assertStringContainsString('Physical disks', $run['items'][0]['message']);
        self::assertSame([$vm['disk'], $vm['nvram']], $this->manifest($config)['items'][0]['paths']);
    }

    public function testCancellingDuringAMachineBackupStillMergesItsSnapshot(): void
    {
        $vm = $this->env->machine('ha', 'disk');
        $this->env->runner->onRun = function (array $argv) use ($vm): void {
            if (in_array('backup', $argv, true) && in_array($vm['disk'], $argv, true)) {
                Files::ensureDir($this->env->paths->stateDir);
                touch($this->env->paths->cancelFile());
            }
        };
        $run = $this->backup($this->env->config(['vm:ha' => ['enabled' => true]]));
        self::assertSame('cancelled', $run['status']);
        self::assertContains('merge ha hdc', $this->env->vms->calls);
        self::assertFileDoesNotExist($vm['disk'] . VmSnapshots::SUFFIX);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testAMachineMissingFromTheServerIsRegisteredAndStarted(): void
    {
        $vm = $this->env->machine('ha', 'the disk');
        $this->env->vms->machines['ha']['autostart'] = true;
        $config = $this->env->config(['vm:ha' => ['enabled' => true]]);
        self::assertSame('success', $this->backup($config)['status']);

        // The server was rebuilt: no machine, no disk.
        Files::removeTree(dirname($vm['disk']));
        unlink($vm['nvram']);
        $this->env->vms->names = [];
        $this->env->vms->machines = [];
        $this->env->vms->calls = [];

        $result = $this->restore($config, ['items' => ['vm:ha']]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame(['define ha', 'autostart ha', 'start ha'], $this->env->vms->calls);
        self::assertSame('the disk', file_get_contents($vm['disk']));
        self::assertSame('nvram of ha', file_get_contents($vm['nvram']));
        self::assertStringContainsString('registered again', $result['items'][0]['message']);
    }

    public function testDefinitionsAndDisksRestoredTogetherStartTheMachineOnce(): void
    {
        $vm = $this->env->machine('ha', 'the disk');
        file_put_contents($this->env->paths->libvirtDir . '/ha.xml', $this->env->vms->machines['ha']['xml']);
        $config = $this->env->config(['vms' => ['enabled' => true], 'vm:ha' => ['enabled' => true]]);
        self::assertSame('success', $this->backup($config)['status']);

        Files::removeTree(dirname($vm['disk']));
        $this->env->vms->names = [];
        $this->env->vms->machines = [];
        $this->env->vms->calls = [];

        $result = $this->restore($config, ['items' => ['vm:ha', 'vms']]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame(['vms', 'vm:ha'], array_column($result['items'], 'id'), 'definitions first');
        self::assertSame(['define ha', 'start ha'], $this->env->vms->calls);
        self::assertSame('the disk', file_get_contents($vm['disk']));
    }

    public function testAFailedMachineRestorePutsTheDiskBackAndStartsItAgain(): void
    {
        $vm = $this->env->machine('ha', 'backed up');
        $config = $this->env->config(['vm:ha' => ['enabled' => true]]);
        $this->backup($config);
        file_put_contents($vm['disk'], 'current');
        $this->env->vms->calls = [];

        $this->env->runner->failOn = 'restore';
        $result = $this->restore($config, ['items' => ['vm:ha']]);
        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('previous data was put back', $result['items'][0]['message']);
        self::assertSame('current', file_get_contents($vm['disk']));
        self::assertSame(['stop ha', 'start ha'], $this->env->vms->calls);
        self::assertTrue($this->env->vms->machines['ha']['running']);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testAKilledMachineRestoreIsUndoneAndTheMachineStarted(): void
    {
        $vm = $this->env->machine('ha', 'current', false);
        $aside = $vm['disk'] . '.lifeboat-previous-x';
        rename($vm['disk'], $aside);
        file_put_contents($vm['disk'], 'half restored');
        (new Journal($this->env->paths))->restoring('vm:ha', true, [$vm['disk'] => $aside], []);

        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['recover']));
        self::assertSame('current', file_get_contents($vm['disk']));
        self::assertSame(['start ha'], $this->env->vms->calls);
        self::assertSame([], $this->env->containers->calls, 'a machine is never mistaken for a container');
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testKeepsThePreviousDiskWhenAsked(): void
    {
        $vm = $this->env->machine('ha', 'v1', false);
        $config = $this->env->config(['vm:ha' => ['enabled' => true]]);
        $this->backup($config);
        file_put_contents($vm['disk'], 'v2');
        $result = $this->restore($config, ['items' => ['vm:ha'], 'keepPrevious' => true]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame('v1', file_get_contents($vm['disk']));
        $previous = glob($vm['disk'] . '.lifeboat-previous-*') ?: [];
        self::assertCount(1, $previous);
        self::assertSame('v2', file_get_contents($previous[0]));
        self::assertSame([], $this->env->vms->calls, 'a machine that was off stays off');
    }

    public function testTheContainerThatProvidesDnsIsNeverStopped(): void
    {
        $dir = $this->env->container('dns-filter', ['conf.yaml' => 'x']);
        $this->env->containers->list['dns-filter']['ip'] = '192.0.2.5';
        file_put_contents($this->env->paths->resolvConf, "# made by dhcp\ndomain lan\nnameserver 192.0.2.5\n");
        $run = $this->backup($this->env->config(['container:dns-filter' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]));
        self::assertSame('success', $run['status'], $run['message']);
        self::assertSame([], $this->env->containers->calls, 'stopping it would take the internet away from the backup');
        self::assertStringContainsString('DNS', $run['items'][0]['message']);
        self::assertTrue(array_column($this->env->app->inventory->items()['items'], null, 'id')['container:dns-filter']['keepRunning']);
    }

    public function testAContainerTheBackupNeedsIsStartedAgainStraightAway(): void
    {
        $dir = $this->env->container('gateway', ['f' => 'x']);
        $config = $this->env->config(['container:gateway' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);
        // Names resolve only while the gateway container is running.
        $resolves = fn (array $hosts): bool => $this->env->containers->list['gateway']['running'];
        $id = JobState::newId('backup');
        $job = new BackupJob(
            $this->env->paths,
            $this->env->app->destinations,
            $this->env->containers,
            new JobState($this->env->paths, 'backup', $id),
            static fn (): bool => false,
            $this->env->vms,
            $resolves
        );
        $runningDuringCopy = null;
        $this->env->runner->onRun = function (array $argv) use ($dir, &$runningDuringCopy): void {
            if (in_array('backup', $argv, true) && in_array($dir, $argv, true)) {
                $runningDuringCopy ??= $this->env->containers->list['gateway']['running'];
            }
        };
        $run = $job->run($config, $id, 'manual');
        self::assertSame(['stop gateway', 'start gateway'], $this->env->containers->calls);
        self::assertTrue($runningDuringCopy, 'it is running again before anything is uploaded');
        self::assertStringContainsString('copied while running', $run['items'][0]['message']);
        self::assertNotSame([], $run['items'][0]['snapshots']);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testAnExtraFolderIsBackedUpAndRestoredExactly(): void
    {
        $dir = $this->env->paths->mountRoot . '/user/documents';
        Files::ensureDir($dir . '/tax', 0755);
        file_put_contents($dir . '/letter.txt', 'dear sir');
        file_put_contents($dir . '/tax/2026.pdf', 'numbers');
        $original = TestEnv::snapshot($dir);
        $config = $this->env->config(['folder:documents' => ['enabled' => true, 'name' => 'Documents', 'paths' => [$dir]]]);

        $run = $this->backup($config);
        self::assertSame('success', $run['status'], $run['message']);
        self::assertSame('Documents', $run['items'][0]['name']);
        $item = $this->manifest($config)['items'][0];
        self::assertSame(['folder', 'folder:documents', [$dir]], [$item['type'], $item['id'], $item['paths']]);

        file_put_contents($dir . '/letter.txt', 'scribbled over');
        unlink($dir . '/tax/2026.pdf');
        file_put_contents($dir . '/stray.txt', 'should not survive');
        $result = $this->restore($config, ['items' => ['folder:documents'], 'keepPrevious' => false]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame($original, TestEnv::snapshot($dir));
        self::assertSame([], $this->env->containers->calls);
    }

    public function testAFailedFolderRestorePutsTheFolderBack(): void
    {
        $dir = $this->env->paths->mountRoot . '/user/photos';
        Files::ensureDir($dir, 0755);
        file_put_contents($dir . '/a.jpg', 'backed up');
        $config = $this->env->config(['folder:photos' => ['enabled' => true, 'paths' => [$dir]]]);
        $this->backup($config);
        file_put_contents($dir . '/a.jpg', 'current');

        $journal = [];
        $this->env->runner->onRun = function (array $argv) use (&$journal): void {
            if (in_array('restore', $argv, true)) {
                $journal = Files::readJson($this->env->paths->stateDir . '/journal.json') ?? [];
            }
        };
        $this->env->runner->failOn = 'restore';
        $result = $this->restore($config, ['items' => ['folder:photos']]);
        self::assertSame([$dir], array_keys($journal['restores']['folder:photos']['moved'] ?? []));
        self::assertSame('failed', $result['status']);
        self::assertSame(['a.jpg' => 'current'], TestEnv::snapshot($dir));
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testNothingIsRestoredOntoADiskThatIsNotThere(): void
    {
        $pool = $this->env->paths->mountRoot . '/cache';
        Files::ensureDir($pool . '/stuff', 0755);
        file_put_contents($pool . '/stuff/f', 'x');
        $config = $this->env->config(['folder:stuff' => ['enabled' => true, 'paths' => [$pool . '/stuff']]]);
        $this->backup($config);

        // The replacement server has no pool called "cache": writing there would fill memory.
        Files::removeTree($pool);
        $result = $this->restore($config, ['items' => ['folder:stuff']]);
        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('is not available on this server', $result['items'][0]['message']);
        self::assertDirectoryDoesNotExist($pool);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }
}
