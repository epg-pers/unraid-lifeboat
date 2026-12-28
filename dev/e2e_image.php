<?php

declare(strict_types=1);

/*
 * End-to-end test of container image backup against real Docker, on an Unraid server.
 *
 * Creates a throwaway container from an image that exists only on the server,
 * saves the image into a backup, deletes both, then loads the image back and
 * creates the container again from its saved settings.
 *
 * It uses its own storage under /tmp and touches no other container. Run it on the server:
 *
 *   php dev/e2e_image.php
 */

use Lifeboat\BackupJob;
use Lifeboat\Restic;
use Lifeboat\System\DockerHost;
use Lifeboat\System\ProcessRunner;

$plugin = dirname(__DIR__) . '/plugin/src/usr/local/emhttp/plugins/lifeboat';
require $plugin . '/lib/autoload.php';

const NAME = 'lifeboat-e2e-container';
const IMAGE = 'lifeboat-e2e-image:latest';
const BASE = 'php:8.3-cli-alpine';
$root = '/tmp/lifeboat-e2e-image';

function sh(string $command, bool $check = true): string
{
    exec($command . ' 2>&1', $out, $code);
    if ($check && $code !== 0) {
        throw new RuntimeException("$command failed: " . implode("\n", $out));
    }
    return trim(implode("\n", $out));
}

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException("FAILED: $what");
    }
    echo "  ok: $what\n";
}

function cleanup(string $root): void
{
    sh('docker rm -f ' . NAME . ' ' . NAME . '-seed', false);
    sh('docker rmi ' . IMAGE, false);
    sh('rm -rf ' . escapeshellarg($root), false);
}

cleanup($root);
mkdir("$root/data", 0755, true);
try {
    echo "== A container whose image exists only here\n";
    sh('docker create --name ' . NAME . '-seed ' . BASE . ' true');
    sh('docker commit -c ' . escapeshellarg('CMD ["sleep", "86400"]') . ' ' . NAME . '-seed ' . IMAGE);
    sh('docker rm ' . NAME . '-seed');
    sh('docker run -d --name ' . NAME . " -e LIFEBOAT_TEST=yes -p 127.0.0.1:18999:80/tcp -v $root/data:/data --restart unless-stopped --label lifeboat.test=1 " . IMAGE);
    $imageId = sh("docker image inspect --format '{{.Id}}' " . IMAGE);

    $runner = new ProcessRunner();
    $docker = new DockerHost($runner);
    $found = null;
    foreach ($docker->containers() as $c) {
        if ($c['name'] === NAME) {
            $found = $c;
        }
        if (in_array($c['image'], ['php:8.3-cli-alpine'], true)) {
            check(empty($c['localImage']), 'a pulled image is not called local');
        }
    }
    check($found !== null && $found['localImage'] === true, 'the image is recognised as existing only on this server');
    check($found['imageSize'] > 1_000_000, 'its size is known: ' . round($found['imageSize'] / 1e6) . ' MB');
    $spec = $found['spec'];
    echo '  settings: ' . json_encode($spec, JSON_UNESCAPED_SLASHES) . "\n";
    check($spec['env'] === ['LIFEBOAT_TEST=yes'], 'only the settings the image does not already have are kept');

    echo "== Saving the image into a backup\n";
    $restic = new Restic($runner, '/usr/local/sbin/lifeboat-restic', "$root/repo", 'e2e-password', [], "$root/cache");
    $restic->init();
    $started = microtime(true);
    $saved = $restic->backupOutput('run1', 'image:' . NAME, BackupJob::IMAGE_FILE, $docker->saveImageCommand($found['imageId']));
    check($saved['snapshot'] !== '', 'saved as ' . $saved['snapshot'] . ' in ' . round(microtime(true) - $started, 1) . ' s, ' . round($saved['bytesAdded'] / 1e6) . ' MB stored');
    $again = $restic->backupOutput('run2', 'image:' . NAME, BackupJob::IMAGE_FILE, $docker->saveImageCommand($found['imageId']));
    check($again['bytesAdded'] < $saved['bytesAdded'] / 20, 'saving the same image again stores almost nothing: ' . round($again['bytesAdded'] / 1e3) . ' kB');

    echo "== The server loses the container and the image\n";
    sh('docker rm -f ' . NAME);
    sh('docker rmi ' . IMAGE);
    check(!$docker->hasImage(IMAGE), 'the image is gone');

    echo "== Restoring\n";
    $restic->pipe($saved['snapshot'], '/' . BackupJob::IMAGE_FILE, $docker->loadImageCommand());
    check(!$docker->hasImage(IMAGE), 'saved by its id, the image comes back without its name');
    $docker->tagImage($found['imageId'], IMAGE);
    check($docker->hasImage(IMAGE), 'and is given its name again');
    check(sh("docker image inspect --format '{{.Id}}' " . IMAGE) === $imageId, 'and it is the very same image');
    $docker->create(NAME, $spec);
    $docker->start(NAME);
    $now = json_decode(sh('docker inspect ' . NAME), true)[0];
    check($now['State']['Running'] === true, 'the container was created from its saved settings and runs');
    check(in_array('LIFEBOAT_TEST=yes', $now['Config']['Env'], true), 'with its variable');
    check($now['HostConfig']['Binds'] === ["$root/data:/data"], 'its folder');
    check($now['HostConfig']['PortBindings']['80/tcp'][0] === ['HostIp' => '127.0.0.1', 'HostPort' => '18999'], 'its port');
    check($now['HostConfig']['RestartPolicy']['Name'] === 'unless-stopped', 'its restart rule');
    check(($now['Config']['Labels']['lifeboat.test'] ?? '') === '1', 'and its label');
    check($now['Config']['Cmd'] === ['sleep', '86400'], 'running the image\'s own command');

    echo "== A download that breaks off is not mistaken for an image\n";
    try {
        $restic->pipe('00000000', '/' . BackupJob::IMAGE_FILE, $docker->loadImageCommand());
        check(false, 'a missing snapshot must fail');
    } catch (Throwable $e) {
        check(true, 'reported: ' . substr($e->getMessage(), 0, 80));
    }
    echo "== Cancelling stops both programs of a load\n";
    $started = microtime(true);
    $stopping = new Restic(new ProcessRunner(static fn (): bool => microtime(true) - $started > 2), '/usr/local/sbin/lifeboat-restic', "$root/repo", 'e2e-password', [], "$root/cache");
    try {
        // A reader that never finishes stands in for a very large image.
        $stopping->pipe($saved['snapshot'], '/' . BackupJob::IMAGE_FILE, ['sleep', '8642']);
        check(false, 'a cancelled load must not report success');
    } catch (Throwable $e) {
        check(microtime(true) - $started < 15, 'stopped ' . round(microtime(true) - $started, 1) . ' s after being asked');
    }
    for ($i = 0; $i < 20 && sh('pgrep -x sleep -a | grep 8642', false) !== ''; $i++) {
        usleep(250_000);
    }
    check(sh('pgrep -x sleep -a | grep 8642', false) === '', 'and nothing was left running after ' . ($i * 0.25) . ' s');

    echo "\nPASSED\n";
} finally {
    cleanup($root);
}
