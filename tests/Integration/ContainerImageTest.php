<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use Lifeboat\BackupJob;
use Lifeboat\JobState;
use Lifeboat\Manifest;
use Lifeboat\Restic;
use Lifeboat\RestoreJob;
use Lifeboat\System\DockerHost;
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
        $this->env->containers->images["id-of-$name"] = $this->env->root . "/$name.image";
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
        self::assertGreaterThan(0, $run['items'][0]['imageBytesAdded'], 'the image is counted apart, as the size does not include it');
        self::assertGreaterThan($run['items'][0]['imageBytesAdded'], $run['items'][0]['bytesAdded']);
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
        $this->forget('homemade');

        $run = $this->restore($config, ['items' => ['container:homemade']]);
        self::assertSame('success', $run['status'], json_encode($run));
        self::assertSame($saved, file_get_contents($this->env->root . '/loaded.tar'));
        self::assertStringContainsString('image was loaded from the backup', $run['items'][0]['message']);
        $calls = $this->env->containers->calls;
        self::assertLessThan(array_search('recreate homemade', $calls, true), array_search('load image', $calls, true));
        self::assertNotFalse(array_search('load image', $calls, true));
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
        $this->forget('homemade');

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

    public function testAContainerThatKeepsNoDataHasJustItsImageSavedAndIsCreatedAgain(): void
    {
        $config = $this->withContainer('stateless', true, 'auto', false);
        $config['items']['container:stateless']['paths'] = [];
        $run = $this->backup($config);
        self::assertSame('success', $run['items'][0]['status'], json_encode($run));
        $item = $this->manifest($config)['items'][0];
        self::assertSame([], $item['paths']);
        self::assertSame($item['snapshot'], $item['imageSnapshot']);

        // Still on the server: nothing is stopped and nothing is written.
        $this->env->containers->calls = [];
        $run = $this->restore($config, ['items' => ['container:stateless']]);
        self::assertSame('success', $run['status'], json_encode($run));
        self::assertSame([], $this->env->containers->calls);
        self::assertFileDoesNotExist('/' . BackupJob::IMAGE_FILE);

        $this->forget('stateless');
        $run = $this->restore($config, ['items' => ['container:stateless']]);
        self::assertSame('success', $run['status'], json_encode($run));
        self::assertContains('create stateless from example/stateless:latest', $this->env->containers->calls);
        self::assertFileDoesNotExist('/' . BackupJob::IMAGE_FILE, 'the image goes to Docker, never onto the disk');
    }

    public function testTheImageTheContainerRunsIsSavedAndGetsItsNameBack(): void
    {
        $config = $this->withContainer('homemade', true);
        $this->backup($config);
        self::assertContains('save image id-of-homemade', $this->env->containers->calls, 'saved by what runs, not by what the name points at today');
        $this->forget('homemade');
        $run = $this->restore($config, ['items' => ['container:homemade']]);
        self::assertContains('tag id-of-homemade as example/homemade:latest', $this->env->containers->calls);
        self::assertStringContainsString('image was loaded from the backup.', $run['items'][0]['message']);

        $this->forget('homemade');
        $this->env->containers->failTag = true;
        $run = $this->restore($config, ['items' => ['container:homemade']]);
        self::assertStringContainsString('could not be given the name example/homemade:latest', $run['items'][0]['message']);
    }

    public function testAnImageDockerCannotDescribeIsSavedToBeSafe(): void
    {
        $config = $this->withContainer('unknown', false);
        $this->env->containers->list['unknown']['localImage'] = null;
        $this->backup($config);
        self::assertNotSame('', $this->manifest($config)['items'][0]['imageSnapshot']);
    }

    public function testAContainerThatCannotBeCreatedFromItsSettingsIsAFailureNotASuccess(): void
    {
        $config = $this->withContainer('homemade', true, 'auto', false);
        $this->backup($config);
        $this->forget('homemade');
        $this->env->containers->failCreate = true;
        $run = $this->restore($config, ['items' => ['container:homemade']]);
        self::assertSame('failed', $run['items'][0]['status'], json_encode($run));
        self::assertStringContainsString('The data is back, but the container could not be created', $run['items'][0]['message']);
    }

    public function testSettingsThatCannotBeKeptAreNamedAfterTheRestore(): void
    {
        $config = $this->withContainer('homemade', true, 'auto', false);
        $this->env->containers->list['homemade']['spec']['unsupported'] = ['graphics cards given with --gpus'];
        $this->backup($config);
        $this->forget('homemade');
        $run = $this->restore($config, ['items' => ['container:homemade']]);
        self::assertStringContainsString('must be set again by hand: graphics cards given with --gpus.', $run['items'][0]['message']);
    }

    /** The server is rebuilt: no container, no image. */
    private function forget(string $name): void
    {
        unset($this->env->containers->list[$name], $this->env->containers->images["example/$name:latest"], $this->env->containers->images["id-of-$name"]);
        $this->env->containers->calls = [];
    }

    public function testTheCreateCommandIsBuiltFromSavedSettings(): void
    {
        $inspect = [
            'Id' => str_repeat('ab', 32),
            'Config' => ['Image' => 'garden-cam:latest', 'Env' => ['PATH=/usr/bin', 'TOKEN=abc'], 'Cmd' => ['python', 'app.py'], 'Entrypoint' => null,
                'Labels' => ['maintainer' => 'x', 'net.unraid.docker.icon' => 'http://i/c.png'], 'User' => '', 'Hostname' => 'abababababab'],
            'HostConfig' => ['Binds' => ['/mnt/user/appdata/cam:/data'], 'NetworkMode' => 'bridge', 'Privileged' => false,
                'PortBindings' => ['8080/tcp' => [['HostIp' => '', 'HostPort' => '8145']], '53/udp' => [['HostIp' => '192.168.1.5', 'HostPort' => '53']]],
                'RestartPolicy' => ['Name' => 'unless-stopped', 'MaximumRetryCount' => 0], 'CapAdd' => ['NET_ADMIN'],
                'Devices' => [['PathOnHost' => '/dev/dri', 'PathInContainer' => '/dev/dri', 'CgroupPermissions' => 'rwm']], 'Runtime' => 'runc', 'ShmSize' => 67108864],
            'NetworkSettings' => ['Networks' => ['bridge' => ['IPAddress' => '172.17.0.4', 'IPAMConfig' => null]]],
        ];
        $image = ['Config' => ['Env' => ['PATH=/usr/bin'], 'Cmd' => ['python', 'app.py'], 'Entrypoint' => null, 'Labels' => ['maintainer' => 'x'], 'User' => '']];
        $spec = DockerHost::spec($inspect, $image);
        self::assertSame(['TOKEN=abc'], $spec['env'], 'what the image already sets is left to the image');
        self::assertSame([], $spec['cmd']);
        self::assertSame([], $spec['unsupported']);
        self::assertSame([
            'docker', 'create', '--name', 'cam', '--network=bridge', '--restart=unless-stopped', '--env=TOKEN=abc', '--volume=/mnt/user/appdata/cam:/data',
            '--publish=8145:8080/tcp', '--publish=192.168.1.5:53:53/udp', '--cap-add=NET_ADMIN', '--device=/dev/dri:/dev/dri:rwm',
            '--label=net.unraid.docker.icon=http://i/c.png', '--', 'garden-cam:latest',
        ], DockerHost::createCommand('cam', $spec));
    }

    public function testAnAddressIsKeptOnlyWhenItWasFixedByHand(): void
    {
        $inspect = ['Config' => ['Image' => 'x:1'], 'HostConfig' => ['NetworkMode' => 'mynet'],
            'NetworkSettings' => ['Networks' => ['mynet' => ['IPAddress' => '172.18.0.3', 'IPAMConfig' => null]]]];
        self::assertSame('', DockerHost::spec($inspect, [])['ip'], 'an address Docker handed out would be refused or collide');

        $inspect['NetworkSettings']['Networks'] = ['other' => ['IPAMConfig' => ['IPv4Address' => '10.0.0.9']], 'mynet' => ['IPAMConfig' => ['IPv4Address' => '192.168.1.50']]];
        $spec = DockerHost::spec($inspect, []);
        self::assertSame('192.168.1.50', $spec['ip'], 'the address on the network the container was created on');
        self::assertSame(['its extra networks (other)'], $spec['unsupported']);
        self::assertContains('--ip=192.168.1.50', DockerHost::createCommand('c', $spec));
    }

    public function testSharingAnotherContainersNetworkIsSavedByName(): void
    {
        $vpn = str_repeat('1f', 32);
        $inspect = ['Config' => ['Image' => 'x:1', 'Hostname' => 'vpn'], 'HostConfig' => ['NetworkMode' => "container:$vpn",
            'PortBindings' => ['80/tcp' => [['HostIp' => '', 'HostPort' => '80']]]]];
        $spec = DockerHost::spec($inspect, [], [$vpn => 'gluetun']);
        self::assertSame('container:gluetun', $spec['network']);
        self::assertSame([], $spec['ports'], 'ports and host name belong to the other container');
        self::assertSame('', $spec['hostname']);

        $spec = DockerHost::spec($inspect, [], []);
        self::assertSame('', $spec['network']);
        self::assertSame(['the network of another container, which no longer exists'], $spec['unsupported']);
    }

    public function testConfinementAndOddSettingsSurvive(): void
    {
        $inspect = [
            'Id' => str_repeat('cd', 32),
            'Config' => ['Image' => 'x:1', 'Entrypoint' => [''], 'Cmd' => ['--pass', '', 'go'], 'Tty' => true, 'OpenStdin' => true, 'Hostname' => 'box', 'WorkingDir' => '/srv'],
            'HostConfig' => ['NetworkMode' => 'host', 'CapDrop' => ['ALL'], 'ReadonlyRootfs' => true, 'Init' => true, 'Memory' => 536870912, 'ShmSize' => 1073741824,
                'Sysctls' => ['net.ipv4.ip_forward' => '1'], 'Dns' => ['1.1.1.1'], 'PidMode' => 'host', 'IpcMode' => 'private',
                'Mounts' => [['Type' => 'bind', 'Source' => '/mnt/user/media', 'Target' => '/media', 'ReadOnly' => true], ['Type' => 'bind', 'Source' => '/a,b', 'Target' => '/odd']],
                'DeviceRequests' => [['Driver' => 'nvidia']], 'PortBindings' => ['[::1]' => null, '443/tcp' => [['HostIp' => '::1', 'HostPort' => '443']]]],
        ];
        $spec = DockerHost::spec($inspect, ['Config' => ['Entrypoint' => ['/init'], 'Cmd' => ['run'], 'WorkingDir' => '/']]);
        $command = DockerHost::createCommand('c', $spec);
        foreach (['--cap-drop=ALL', '--read-only', '--init', '--tty', '--interactive', '--memory=536870912', '--shm-size=1073741824', '--sysctl=net.ipv4.ip_forward=1',
            '--dns=1.1.1.1', '--pid=host', '--workdir=/srv', '--network=host', '--mount=type=bind,source=/mnt/user/media,target=/media,readonly'] as $flag) {
            self::assertContains($flag, $command);
        }
        self::assertNotContains('--hostname=box', $command, 'the host network has the server\'s own name');
        self::assertSame(['--entrypoint=', '--', 'x:1', '--pass', '', 'go'], array_slice($command, -6), 'empty arguments are arguments');
        self::assertSame(['a mount at /odd', 'graphics cards given with --gpus'], $spec['unsupported']);
        self::assertSame([], array_filter($command, static fn (string $a): bool => str_starts_with($a, '--publish') || str_starts_with($a, '--ipc')));

        $this->expectExceptionMessage('do not name an image');
        DockerHost::createCommand('cam', ['image' => '--privileged']);
    }
}
