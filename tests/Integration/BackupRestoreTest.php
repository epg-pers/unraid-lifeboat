<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use Lifeboat\BackupJob;
use Lifeboat\Files;
use Lifeboat\JobState;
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
        self::assertSame('network proxynet', $this->env->containers->calls[0]);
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
}
