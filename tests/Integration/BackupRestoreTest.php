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
use PHPUnit\Framework\TestCase;

/**
 * Real backups and restores against a local restic repository.
 */
final class BackupRestoreTest extends TestCase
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
        $job = new BackupJob($this->env->paths, $this->env->app->destinations, $this->env->containers, $state, fn (): bool => $this->env->app->cancelled());
        return $job->run($config, $id, 'manual');
    }

    /**
     * @param array<string,mixed> $config
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function restore(array $config, array $request, ?string $manifestSnapshot = null): array
    {
        $restic = $this->restic($config);
        $manifests = $restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)]);
        $snapshot = $manifestSnapshot ?? end($manifests)['id'];
        $manifest = Manifest::parse($restic->dump($snapshot, '/' . Manifest::FILENAME));
        $id = JobState::newId('restore');
        $state = new JobState($this->env->paths, 'restore', $id);
        $job = new RestoreJob($this->env->paths, $this->env->containers, $this->env->vms, $state, fn (): bool => $this->env->app->cancelled());
        return $job->run($restic, $manifest, $request, $id);
    }

    /**
     * @param array<string,mixed> $config
     */
    private function restic(array $config): Restic
    {
        return $this->env->app->destinations->restic($config['destinations'][0], (string) $config['password']);
    }

    public function testBacksUpAndRestoresAContainerExactly(): void
    {
        $dir = $this->env->container('notes', ['db.sqlite' => 'original database', 'media/a.txt' => 'alpha', 'media/deep/b.txt' => 'beta']);
        $original = TestEnv::snapshot($dir);
        $config = $this->env->config(['container:notes' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);

        $run = $this->backup($config);
        self::assertSame('success', $run['status'], $run['message']);
        self::assertSame(['stop notes', 'start notes'], $this->env->containers->calls);
        self::assertTrue($this->env->containers->list['notes']['running']);
        self::assertNotSame('', $run['destinations']['local']['manifest']);

        // Damage the data: change one file, delete one, add a stray one.
        file_put_contents($dir . '/db.sqlite', 'corrupted');
        unlink($dir . '/media/a.txt');
        file_put_contents($dir . '/stray.txt', 'should not survive');
        $this->env->containers->calls = [];

        $result = $this->restore($config, ['items' => ['container:notes'], 'keepPrevious' => false]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame($original, TestEnv::snapshot($dir));
        self::assertSame(['stop notes', 'start notes'], $this->env->containers->calls);
        self::assertSame([], glob($dir . '.lifeboat-previous-*') ?: []);
    }

    public function testKeepsThePreviousDataWhenAsked(): void
    {
        $dir = $this->env->container('wiki', ['page.md' => 'v1']);
        $config = $this->env->config(['container:wiki' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $this->backup($config);
        file_put_contents($dir . '/page.md', 'v2');

        $result = $this->restore($config, ['items' => ['container:wiki'], 'keepPrevious' => true]);
        self::assertSame('success', $result['status']);
        self::assertSame('v1', file_get_contents($dir . '/page.md'));
        $previous = glob($dir . '.lifeboat-previous-*') ?: [];
        self::assertCount(1, $previous);
        self::assertSame('v2', file_get_contents($previous[0] . '/page.md'));
    }

    public function testLiveModeDoesNotStopTheContainer(): void
    {
        $dir = $this->env->container('live', ['f' => 'x']);
        $run = $this->backup($this->env->config(['container:live' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]));
        self::assertSame('success', $run['status']);
        self::assertSame([], $this->env->containers->calls);
    }

    public function testAStoppedContainerStaysStopped(): void
    {
        $dir = $this->env->container('idle', ['f' => 'x'], false);
        $run = $this->backup($this->env->config(['container:idle' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]));
        self::assertSame('success', $run['status']);
        self::assertSame([], $this->env->containers->calls);
        self::assertFalse($this->env->containers->list['idle']['running']);
    }

    public function testRecreatesAMissingContainerFromItsTemplate(): void
    {
        $dir = $this->env->container('gone', ['data.bin' => 'payload']);
        file_put_contents($this->env->paths->autostartFile, "other\ngone 5\n");
        $config = $this->env->config(['container:gone' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);
        $this->backup($config);

        // Simulate a new server: no container, no data, no template.
        unset($this->env->containers->list['gone']);
        Files::removeTree($dir);
        unlink($this->env->paths->templatesDir . '/my-gone.xml');
        file_put_contents($this->env->paths->autostartFile, '');
        $this->env->containers->calls = [];

        $result = $this->restore($config, ['items' => ['container:gone']]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame('payload', file_get_contents($dir . '/data.bin'));
        self::assertFileExists($this->env->paths->templatesDir . '/my-gone.xml');
        self::assertSame(['recreate gone', 'start gone'], $this->env->containers->calls);
        self::assertStringContainsString('gone', (string) file_get_contents($this->env->paths->autostartFile));
    }

    public function testOneFailingItemDoesNotStopTheOthers(): void
    {
        $good = $this->env->container('good', ['f' => 'x']);
        $this->env->containers->add('empty', []);
        $config = $this->env->config([
            'container:empty' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$this->env->root . '/appdata/does-not-exist']],
            'container:good' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$good]],
        ]);
        $run = $this->backup($config);
        self::assertSame('warning', $run['status']);
        $byId = array_column($run['items'], null, 'id');
        self::assertSame('failed', $byId['container:empty']['status']);
        self::assertSame('success', $byId['container:good']['status']);
    }

    public function testContainerIsRestartedEvenWhenItsBackupFails(): void
    {
        $dir = $this->env->container('fragile', ['f' => 'x']);
        $config = $this->env->config(['container:fragile' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);
        $this->env->runner->failOn = 'backup';

        $run = $this->backup($config);
        self::assertSame('failed', $run['status']);
        self::assertSame(['stop fragile', 'start fragile'], $this->env->containers->calls);
        self::assertTrue($this->env->containers->list['fragile']['running']);
    }

    public function testReportsWhenAContainerCannotBeStartedAgain(): void
    {
        $dir = $this->env->container('stuck', ['f' => 'x']);
        $this->env->containers->failStart = true;
        $run = $this->backup($this->env->config(['container:stuck' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]));
        self::assertSame('warning', $run['status']);
        self::assertTrue($run['items'][0]['restartFailed']);
        self::assertStringContainsString('could not be started again', $run['items'][0]['message']);
    }

    public function testRestoresChosenFlashSettingsOnly(): void
    {
        $flash = $this->env->paths->flashConfig;
        Files::ensureDir($flash . '/shares', 0755);
        file_put_contents($flash . '/shares/media.cfg', 'shareUseCache="no"');
        file_put_contents($flash . '/network.cfg', 'IPADDR="192.168.1.5"');
        file_put_contents($this->env->paths->templatesDir . '/my-app.xml', '<Container/>');
        $config = $this->env->config(['flash' => ['enabled' => true]]);
        self::assertSame('success', $this->backup($config)['status']);

        file_put_contents($flash . '/shares/media.cfg', 'changed');
        file_put_contents($flash . '/network.cfg', 'changed');
        unlink($this->env->paths->templatesDir . '/my-app.xml');

        $result = $this->restore($config, ['items' => ['flash'], 'flashCategories' => ['shares', 'docker_templates']]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame('shareUseCache="no"', file_get_contents($flash . '/shares/media.cfg'));
        self::assertFileExists($this->env->paths->templatesDir . '/my-app.xml');
        self::assertSame('changed', file_get_contents($flash . '/network.cfg'), 'system settings were not selected');
    }

    public function testRestoringPluginsNeverOverwritesLifeboatsOwnSettings(): void
    {
        $config = $this->env->config(['flash' => ['enabled' => true]]);
        $this->backup($config);
        $changed = $this->env->app->config->save(['schedule' => ['time' => '05:00']] + $config);
        $this->restore($changed, ['items' => ['flash'], 'flashCategories' => ['plugins']]);
        self::assertSame('05:00', $this->env->app->config->load()['schedule']['time']);
    }

    public function testDisasterRestoreAdoptsTheSavedSettings(): void
    {
        $config = $this->env->config(['flash' => ['enabled' => true]]);
        $this->backup($config);
        unlink($this->env->paths->configFile());

        $result = $this->restore($config, ['items' => [], 'adoptConfig' => true]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertTrue($this->env->app->config->load()['setupComplete']);
        self::assertSame($config['password'], $this->env->app->config->load()['password']);
    }

    public function testRegistersMissingVirtualMachinesOnly(): void
    {
        $libvirt = $this->env->paths->libvirtDir;
        file_put_contents($libvirt . '/HomeAssistant.xml', '<domain><name>HomeAssistant</name></domain>');
        file_put_contents($libvirt . '/Windows.xml', '<domain><name>Windows</name></domain>');
        file_put_contents($libvirt . '/nvram/abc_VARS.fd', 'nvram');
        $config = $this->env->config(['vms' => ['enabled' => true]]);
        $this->backup($config);

        unlink($libvirt . '/nvram/abc_VARS.fd');
        $this->env->vms->names = ['Windows'];
        $result = $this->restore($config, ['items' => ['vms']]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame(['Windows', 'HomeAssistant'], $this->env->vms->names);
        self::assertFileExists($libvirt . '/nvram/abc_VARS.fd');
        self::assertStringContainsString('left unchanged: Windows', $result['items'][0]['message']);
    }

    public function testCreatesMissingDockerNetworksBeforeContainers(): void
    {
        $dir = $this->env->container('web', ['f' => 'x']);
        $this->env->containers->networks = [['name' => 'proxynet', 'driver' => 'bridge', 'subnet' => '172.30.0.0/24', 'gateway' => '172.30.0.1']];
        $config = $this->env->config(['container:web' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $this->backup($config);
        $this->env->containers->networks = [];
        $this->env->containers->calls = [];
        $this->restore($config, ['items' => ['container:web']]);
        self::assertSame(['network proxynet'], array_slice($this->env->containers->calls, 0, 1));
    }

    public function testRestoresAnOlderRun(): void
    {
        $dir = $this->env->container('versions', ['f' => 'first']);
        $config = $this->env->config(['container:versions' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $first = $this->backup($config)['destinations']['local']['manifest'];
        file_put_contents($dir . '/f', 'second');
        $this->backup($config);
        $this->restore($config, ['items' => ['container:versions']], $first);
        self::assertSame('first', file_get_contents($dir . '/f'));
    }

    public function testWrongPasswordIsExplained(): void
    {
        $dir = $this->env->container('secret', ['f' => 'x']);
        $config = $this->env->config(['container:secret' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $this->backup($config);
        $wrong = ['password' => 'a different password!'] + $config;
        $run = $this->backup($wrong);
        self::assertSame('failed', $run['status']);
        self::assertStringContainsString('password is wrong', $run['destinations']['local']['message']);
    }

    public function testRetentionRemovesBackupsInBetween(): void
    {
        $dir = $this->env->container('keep', ['f' => '1']);
        $config = $this->env->config(['container:keep' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $this->backup($config);
        file_put_contents($dir . '/f', '2');
        $this->backup($config);
        file_put_contents($dir . '/f', '3');
        $third = $this->backup($config);
        self::assertSame('success', $third['status'], $third['message']);
        $snapshots = $this->restic($config)->snapshots([Restic::itemTag('container:keep')]);
        // All three ran today. A daily policy keeps the newest of the day; restic also keeps
        // the very first snapshot until the policy's history is full. The middle one goes.
        self::assertCount(2, $snapshots);
        self::assertSame($third['items'][0]['snapshots']['local'], end($snapshots)['id']);
        $this->assertEveryListedRunIsComplete($config);
    }

    /**
     * @param array<string,mixed> $config
     */
    private function assertEveryListedRunIsComplete(array $config): void
    {
        $restic = $this->restic($config);
        $present = array_column($restic->snapshots([Restic::TAG]), 'id');
        $manifests = $restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)]);
        self::assertNotSame([], $manifests);
        foreach ($manifests as $snap) {
            foreach (Manifest::parse($restic->dump($snap['id'], '/' . Manifest::FILENAME))['items'] as $item) {
                self::assertContains($item['snapshot'], $present, 'a backup that is still listed has lost one of its items');
            }
        }
    }

    public function testRetentionNeverBreaksARunThatIsStillListed(): void
    {
        $dir = $this->env->container('keep', ['f' => '1']);
        $config = $this->env->config(['container:keep' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $this->backup($config);
        // A run whose index cannot be saved leaves item snapshots that no listed backup refers to.
        file_put_contents($dir . '/f', '2');
        $this->env->runner->failOn = '--stdin';
        $broken = $this->backup($config);
        $this->env->runner->failOn = null;
        self::assertSame('failed', $broken['status']);
        file_put_contents($dir . '/f', '3');
        self::assertSame('success', $this->backup($config)['status']);

        $this->assertEveryListedRunIsComplete($config);
        $ids = array_column($this->restic($config)->snapshots([Restic::itemTag('container:keep')]), 'id');
        self::assertNotContains($broken['items'][0]['snapshots']['local'], $ids, 'snapshots of a run with no index are cleaned up');
    }

    public function testRestoreLeavesAFolderThatWasNotInTheBackupAlone(): void
    {
        $dir = $this->env->container('grow', ['f' => 'x']);
        $later = $this->env->root . '/appdata/grow-later';
        $config = $this->env->config(['container:grow' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir, $later]]]);
        self::assertSame('warning', $this->backup($config)['status'], 'a missing folder is reported');
        mkdir($later);
        file_put_contents($later . '/new', 'made after the backup');

        $result = $this->restore($config, ['items' => ['container:grow'], 'keepPrevious' => false]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertSame('made after the backup', file_get_contents($later . '/new'));
    }

    public function testRestoreNeverDeletesFilesThatWereExcludedFromTheBackup(): void
    {
        $dir = $this->env->container('cache', ['keep.db' => 'data', 'skip.tmp' => 'not backed up']);
        $config = $this->env->config(['container:cache' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir], 'excludes' => ['*.tmp']]]);
        $this->backup($config);

        $result = $this->restore($config, ['items' => ['container:cache'], 'keepPrevious' => false]);
        self::assertSame('success', $result['status'], $result['message']);
        self::assertFileDoesNotExist($dir . '/skip.tmp');
        $aside = glob($dir . '.lifeboat-previous-*') ?: [];
        self::assertCount(1, $aside, 'the previous copy is kept because it holds the only copy of the excluded file');
        self::assertSame('not backed up', file_get_contents($aside[0] . '/skip.tmp'));
        self::assertStringContainsString('leaves some files out', $result['items'][0]['message']);
    }

    public function testAFailedRestorePutsEverythingBack(): void
    {
        $dir = $this->env->container('safe', ['f' => 'backed up']);
        $config = $this->env->config(['container:safe' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);
        $this->backup($config);
        file_put_contents($dir . '/f', 'current');
        $this->env->containers->calls = [];

        $journal = [];
        $this->env->runner->onRun = function (array $argv) use (&$journal): void {
            if (in_array('restore', $argv, true)) {
                $journal = Files::readJson($this->env->paths->stateDir . '/journal.json') ?? [];
            }
        };
        $this->env->runner->failOn = 'restore';
        $result = $this->restore($config, ['items' => ['container:safe']]);
        self::assertSame([$dir], array_keys($journal['restores']['safe']['moved'] ?? []), 'the move is in the journal before data is written');
        self::assertArrayHasKey('safe', $journal['stopped'] ?? []);
        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('previous data was put back', $result['items'][0]['message']);
        self::assertSame(['f' => 'current'], TestEnv::snapshot($dir));
        self::assertSame([], glob($dir . '.lifeboat-previous-*'));
        self::assertSame(['stop safe', 'start safe'], $this->env->containers->calls);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testNestedFoldersAreRestoredAndRolledBackAsOne(): void
    {
        $dir = $this->env->container('nest', ['f' => 'outer', 'inner/g' => 'inner']);
        $config = $this->env->config(['container:nest' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir . '/inner', $dir]]]);
        $this->backup($config);
        file_put_contents($dir . '/inner/g', 'changed');

        $this->env->runner->failOn = 'restore';
        self::assertSame('failed', $this->restore($config, ['items' => ['container:nest']])['status']);
        self::assertSame(['f' => 'outer', 'inner/g' => 'changed'], TestEnv::snapshot($dir));

        $this->env->runner->failOn = null;
        self::assertSame('success', $this->restore($config, ['items' => ['container:nest']])['status']);
        self::assertSame(['f' => 'outer', 'inner/g' => 'inner'], TestEnv::snapshot($dir));
    }

    public function testContainersAreNotCopiedWhenDockerCannotBeRead(): void
    {
        $dir = $this->env->container('db', ['f' => 'x']);
        $config = $this->env->config(['flash' => ['enabled' => true], 'container:db' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);
        $this->env->containers->down = true;
        $run = $this->backup($config);
        self::assertSame('warning', $run['status']);
        $byId = array_column($run['items'], null, 'id');
        self::assertSame('success', $byId['flash']['status']);
        self::assertSame('failed', $byId['container:db']['status']);
        self::assertStringContainsString('Docker could not be read', $byId['container:db']['message']);
    }

    public function testCancellingABackupStartsItsContainerAgain(): void
    {
        $dir = $this->env->container('busy', ['f' => str_repeat('x', 100000)]);
        $config = $this->env->config(['container:busy' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$dir]]]);
        // The user presses Cancel while the container is stopped for its copy.
        $journalled = false;
        $this->env->containers->onStop = function (string $name) use (&$journalled): void {
            $journalled = !(new Journal($this->env->paths))->isEmpty();
            touch($this->env->paths->cancelFile());
        };
        $run = $this->backup($config);
        self::assertTrue($journalled, 'the stop is written down before it happens, so a killed job can be undone');
        self::assertSame('cancelled', $run['status']);
        self::assertStringContainsString('started again', $run['message']);
        self::assertSame(['stop busy', 'start busy'], $this->env->containers->calls);
        self::assertTrue($this->env->containers->list['busy']['running']);
        self::assertTrue((new Journal($this->env->paths))->isEmpty());
    }

    public function testAnInterruptedJobIsCleanedUpAfterwards(): void
    {
        $dir = $this->env->container('crash', ['f' => 'current'], false);
        $aside = $dir . '.lifeboat-previous-x';
        rename($dir, $aside);
        mkdir($dir);
        file_put_contents($dir . '/half', 'half restored');
        $journal = new Journal($this->env->paths);
        $journal->restoring('crash', true, [$dir => $aside], []);
        $journal->stopped('other');
        $this->env->containers->add('other', [], false);

        $report = $journal->recover($this->env->containers);
        self::assertCount(3, $report);
        self::assertSame(['f' => 'current'], TestEnv::snapshot($dir));
        self::assertFileDoesNotExist($aside);
        self::assertEqualsCanonicalizing(['start crash', 'start other'], $this->env->containers->calls);
        self::assertTrue($journal->isEmpty());
    }

    public function testSecondDestinationFailingGivesAWarningNotAFailure(): void
    {
        $dir = $this->env->container('two', ['f' => 'x']);
        $config = $this->env->config(['container:two' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        file_put_contents($this->env->root . '/not-a-folder', 'file in the way');
        $config['destinations'][] = ['id' => 'broken', 'name' => 'Broken', 'provider' => 'local', 'enabled' => true,
            'settings' => ['path' => $this->env->root . '/not-a-folder/repo']];
        $run = $this->backup($config);
        self::assertSame('warning', $run['status']);
        self::assertSame('failed', $run['destinations']['broken']['status']);
        self::assertSame('success', $run['items'][0]['status']);
    }

    public function testNothingSelectedFails(): void
    {
        $run = $this->backup($this->env->config([]));
        self::assertSame('failed', $run['status']);
        self::assertSame('Nothing is selected to back up.', $run['message']);
    }

    public function testNothingIsRemovedWhileAnItemKeepsFailing(): void
    {
        $dir = $this->env->container('pool', ['f' => 'only good copy']);
        $config = $this->env->config(['flash' => ['enabled' => true], 'container:pool' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $config['retention'] = ['daily' => 1, 'weekly' => 0, 'monthly' => 0];
        $good = $this->backup($config);
        // The disk holding the container's data disappears; settings still back up every night.
        rename($dir, $dir . '-gone');
        for ($i = 0; $i < 2; $i++) {
            self::assertSame('warning', $this->backup($config)['status']);
        }
        $ids = array_column($this->restic($config)->snapshots([Restic::itemTag('container:pool')]), 'id');
        self::assertContains($good['items'][1]['snapshots']['local'], $ids, 'the last good copy must survive');
        $this->assertEveryListedRunIsComplete($config);
    }

    public function testAPartlyReadBackupNeverCostsThePreviousCopy(): void
    {
        $dir = $this->env->container('part', ['f' => 'x']);
        $config = $this->env->config(['container:part' => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir]]]);
        $this->backup($config);
        $restic = $this->restic($config);
        $manifests = $restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)]);
        $manifest = Manifest::parse($restic->dump(end($manifests)['id'], '/' . Manifest::FILENAME));
        $manifest['items'][0]['partial'] = true; // as recorded when some files could not be read
        $state = new JobState($this->env->paths, 'restore', 'r');
        $job = new RestoreJob($this->env->paths, $this->env->containers, $this->env->vms, $state, static fn (): bool => false);
        $result = $job->run($restic, $manifest, ['items' => ['container:part'], 'keepPrevious' => false], 'r');
        self::assertSame('success', $result['status'], $result['message']);
        self::assertCount(1, glob($dir . '.lifeboat-previous-*') ?: []);
    }
}
