<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use Lifeboat\BackupJob;
use Lifeboat\System\DockerHost;
use Lifeboat\JobState;
use Lifeboat\Manifest;
use Lifeboat\Restic;
use Lifeboat\RestoreJob;
use Lifeboat\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * Saving and loading container images, against a real restic repository and a pretend Docker.
 */
final class ContainerImageTest extends TestCase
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

    /**
     * @return array<string,mixed> the settings, with one container whose image is in the pretend Docker
     */
    private function withContainer(string $name, bool $local, string $choice = 'auto', bool $template = true): array
    {
        $dir = $this->env->container($name, ['data.txt' => 'hello']);
        $image = "example/$name:latest";
        file_put_contents($this->env->root . "/$name.image", str_repeat("layers of $name\n", 2000));
        $this->env->containers->images[$image] = $this->env->root . "/$name.image";
        $this->env->containers->list[$name]['localImage'] = $local;
        $this->env->containers->list[$name]['spec'] = ['image' => $image, 'env' => ['A=1']];
        if (!$template) {
            unlink($this->env->paths->templatesDir . "/my-$name.xml");
        }
        return $this->env->config(["container:$name" => ['enabled' => true, 'mode' => 'live', 'paths' => [$dir], 'image' => $choice]]);
    }

    public function testAnImageThatExistsOnlyHereIsSavedWithoutBeingAsked(): void
    {
        $config = $this->withContainer('homemade', true);
        $run = $this->backup($config);
        self::assertSame('success', $run['status'], json_encode($run));
        $item = $this->manifest($config)['items'][0];
        self::assertMatchesRegularExpression('/^[0-9a-f]{8,64}$/', $item['imageSnapshot']);
        self::assertTrue($item['container']['localImage']);

        $restic = $this->env->app->destinations->restic($config['destinations'][0], (string) $config['password']);
        self::assertSame(file_get_contents($this->env->root . '/homemade.image'), $restic->dump($item['imageSnapshot'], '/' . BackupJob::IMAGE_FILE));
    }

    public function testAPublicImageIsSavedOnlyWhenAsked(): void
    {
        $config = $this->withContainer('public', false);
        $this->backup($config);
        self::assertSame('', $this->manifest($config)['items'][0]['imageSnapshot']);

        $config['items']['container:public']['image'] = 'always';
        $this->backup($config);
        self::assertNotSame('', $this->manifest($config)['items'][0]['imageSnapshot']);
    }

    public function testALocalImageIsLeftOutWhenTheUserSaysSo(): void
    {
        $config = $this->withContainer('homemade', true, 'never');
        $this->backup($config);
        self::assertSame('', $this->manifest($config)['items'][0]['imageSnapshot']);
    }

    public function testAnImageThatCannotBeSavedIsAWarningAndTheDataIsStillBackedUp(): void
    {
        $config = $this->withContainer('homemade', true);
        unlink($this->env->root . '/homemade.image');
        $run = $this->backup($config);
        self::assertSame('warning', $run['items'][0]['status']);
        self::assertStringContainsString('image could not be saved', $run['items'][0]['message']);
        $item = $this->manifest($config)['items'][0];
        self::assertSame('', $item['imageSnapshot']);
        self::assertNotSame('', $item['snapshot']);
    }

    public function testRestoreLoadsTheSavedImageBeforeRecreatingAMissingContainer(): void
    {
        $config = $this->withContainer('homemade', true);
        $this->backup($config);
        $saved = file_get_contents($this->env->root . '/homemade.image');
        // The server is rebuilt: no container, no image.
        unset($this->env->containers->list['homemade'], $this->env->containers->images['example/homemade:latest']);

        $run = $this->restore($config, ['items' => ['container:homemade']]);
        self::assertSame('success', $run['status'], json_encode($run));
        self::assertSame($saved, file_get_contents($this->env->root . '/loaded.tar'));
        self::assertStringContainsString('image was loaded from the backup', $run['items'][0]['message']);
        $calls = $this->env->containers->calls;
        self::assertLessThan(array_search('recreate homemade', $calls, true), array_search('load image', $calls, true));
    }

    public function testAnImageStillOnTheServerIsNotLoadedAgain(): void
    {
        $config = $this->withContainer('homemade', true);
        $this->backup($config);
        unset($this->env->containers->list['homemade']);
        $this->restore($config, ['items' => ['container:homemade']]);
        self::assertNotContains('load image', $this->env->containers->calls);
        self::assertContains('recreate homemade', $this->env->containers->calls);
    }

    public function testAContainerWithoutATemplateIsCreatedAgainFromItsSavedSettings(): void
    {
        $config = $this->withContainer('homemade', true, 'auto', false);
        $this->backup($config);
        $item = $this->manifest($config)['items'][0];
        self::assertSame(['image' => 'example/homemade:latest', 'env' => ['A=1']], $item['container']['spec']);
        unset($this->env->containers->list['homemade'], $this->env->containers->images['example/homemade:latest']);

        $run = $this->restore($config, ['items' => ['container:homemade']]);
        self::assertSame('success', $run['status'], json_encode($run));
        self::assertContains('create homemade from example/homemade:latest', $this->env->containers->calls);
        self::assertContains('start homemade', $this->env->containers->calls);
        self::assertStringContainsString('created again from its saved settings', $run['items'][0]['message']);
        self::assertFileDoesNotExist($this->env->paths->templatesDir . '/my-homemade.xml');
    }

    public function testSettingsAreSavedOnlyForContainersWithoutATemplateAndStayOutOfTheHistory(): void
    {
        $config = $this->withContainer('templated', false);
        $run = $this->backup($config);
        self::assertNull($this->manifest($config)['items'][0]['container']['spec']);
        self::assertStringNotContainsString('A=1', (string) json_encode($run));
    }

    public function testTheCreateCommandIsBuiltFromSavedSettings(): void
    {
        $inspect = [
            'Config' => ['Image' => 'bambu-cam:latest', 'Env' => ['PATH=/usr/bin', 'TOKEN=abc'], 'Cmd' => ['python', 'app.py'], 'Entrypoint' => null,
                'Labels' => ['maintainer' => 'x', 'net.unraid.docker.icon' => 'http://i/c.png'], 'User' => ''],
            'HostConfig' => ['Binds' => ['/mnt/user/appdata/cam:/data'], 'NetworkMode' => 'bridge', 'Privileged' => false,
                'PortBindings' => ['8080/tcp' => [['HostIp' => '', 'HostPort' => '8145']], '53/udp' => [['HostIp' => '192.168.1.5', 'HostPort' => '53']]],
                'RestartPolicy' => ['Name' => 'unless-stopped', 'MaximumRetryCount' => 0], 'CapAdd' => ['NET_ADMIN'],
                'Devices' => [['PathOnHost' => '/dev/dri', 'PathInContainer' => '/dev/dri', 'CgroupPermissions' => 'rwm']], 'Runtime' => 'runc'],
        ];
        $image = ['Config' => ['Env' => ['PATH=/usr/bin'], 'Cmd' => ['python', 'app.py'], 'Entrypoint' => null, 'Labels' => ['maintainer' => 'x'], 'User' => '']];
        $spec = DockerHost::spec($inspect, $image, '172.17.0.4');
        self::assertSame(['TOKEN=abc'], $spec['env'], 'what the image already sets is left to the image');
        self::assertSame([], $spec['cmd']);
        self::assertSame('', $spec['ip'], 'the default network hands out addresses itself');
        self::assertSame([
            'docker', 'create', '--name', 'cam', '--network=bridge', '--restart=unless-stopped', '--env=TOKEN=abc', '--volume=/mnt/user/appdata/cam:/data',
            '--publish=8145:8080/tcp', '--publish=192.168.1.5:53:53/udp', '--cap-add=NET_ADMIN', '--device=/dev/dri:/dev/dri:rwm',
            '--label=net.unraid.docker.icon=http://i/c.png', '--', 'bambu-cam:latest',
        ], DockerHost::createCommand('cam', $spec));

        $inspect['HostConfig']['NetworkMode'] = 'br0';
        $inspect['Config']['Entrypoint'] = ['/init', '--flag'];
        $inspect['Config']['Cmd'] = ['run'];
        $command = DockerHost::createCommand('cam', DockerHost::spec($inspect, $image, '192.168.1.50'));
        self::assertContains('--ip=192.168.1.50', $command);
        self::assertSame(['--entrypoint=/init', '--', 'bambu-cam:latest', '--flag', 'run'], array_slice($command, -5));

        $this->expectExceptionMessage('do not name an image');
        DockerHost::createCommand('cam', ['image' => '--privileged']);
    }
}
