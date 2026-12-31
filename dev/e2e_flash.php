<?php

declare(strict_types=1);

/*
 * End-to-end test of the flash drive ZIP and the restore instructions, on an Unraid server.
 *
 * Backs up the real flash drive twice as a ZIP, downloads it through download.php, and checks the
 * result with unzip and against the files on the stick. The flash drive is only read.
 *
 * It uses its own settings under /tmp and the storage given in LIFEBOAT_DEST, a destination entry
 * as JSON. Use a folder of its own in online storage: about 1 GB is written there, and removed
 * again. The downloaded ZIP is held in memory (/tmp) for a moment. Run it on the server:
 *
 *   LIFEBOAT_DEST='{"id":"e2e","name":"E2E","provider":"r2","settings":{...}}' php dev/e2e_flash.php
 */

use Lifeboat\App;
use Lifeboat\BackupJob;
use Lifeboat\JobState;
use Lifeboat\Paths;

$plugin = dirname(__DIR__) . '/plugin/src/usr/local/emhttp/plugins/lifeboat';
require $plugin . '/lib/autoload.php';

const PASSWORD = 'only for this test';
const PORT = 18998;
$root = '/tmp/lifeboat-e2e-flash';

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException("FAILED: $what");
    }
    echo "  ok: $what\n";
}

function output(string $command): string
{
    exec($command . ' 2>&1', $out, $code);
    if ($code !== 0) {
        throw new RuntimeException("$command failed: " . implode("\n", array_slice($out, -5)));
    }
    return trim(implode("\n", $out));
}

function availableMb(): int
{
    preg_match('/MemAvailable:\s+(\d+)/', (string) file_get_contents('/proc/meminfo'), $m);
    return intdiv((int) ($m[1] ?? 0), 1024);
}

$dest = json_decode((string) getenv('LIFEBOAT_DEST'), true);
if (!is_array($dest)) {
    fwrite(STDERR, "Set LIFEBOAT_DEST to a destination entry (JSON).\n");
    exit(2);
}
exec('rm -rf ' . escapeshellarg($root));
$paths = new Paths(configDir: "$root/config", stateDir: "$root/state", logDir: "$root/log", pluginDir: $plugin, scratchDir: "$root/scratch");
$app = new App($paths);
$server = null;
$restic = $app->destinations->restic($dest, PASSWORD);
$failed = false;
try {
    $config = $app->config->save(['setupComplete' => true, 'password' => PASSWORD, 'destinations' => [$dest],
        'items' => ['flash-zip' => ['enabled' => true]]]);
    $run = [];
    foreach (['First', 'Second'] as $i => $name) {
        echo "== $name backup\n";
        $before = availableMb();
        $lowest = $before;
        $started = microtime(true);
        $id = JobState::newId('backup');
        $watch = static function () use (&$lowest): bool {
            $lowest = min($lowest, availableMb());
            return false;
        };
        $engine = new App($paths, engineRunner: new Lifeboat\System\ProcessRunner($watch));
        $job = new BackupJob($paths, $engine->destinations, $app->containers, new JobState($paths, 'backup', $id), $watch, notes: $app->notes);
        $run = $job->run($config, $id, 'manual');
        check($run['status'] === 'success', 'the backup finished: ' . $run['message']);
        $item = $run['items'][0];
        printf("  %d MB read, %.1f MB stored, %d s, memory available %d MB before and %d MB at the lowest\n", $item['bytesTotal'] / 1e6, $item['bytesAdded'] / 1e6, microtime(true) - $started, $before, $lowest);
        if ($i === 1) {
            check($item['bytesAdded'] < $item['bytesTotal'] / 10, 'the second backup stores little that is new');
        }
        sleep(1);
    }
    check(!str_contains(implode("\n", glob("$root/log/*") ? array_map('file_get_contents', glob("$root/log/*")) : []), 'instructions could not be saved'), 'the restore instructions were saved');

    echo "== Download\n";
    if (availableMb() < 2000) {
        throw new RuntimeException('Not enough memory is free to hold the downloaded ZIP.');
    }
    // Unraid's request filter is switched off here, because it only lets in requests with a logged-in page's token.
    $server = proc_open(['php', '-d', 'auto_prepend_file=', '-S', '127.0.0.1:' . PORT, '-t', $plugin], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', "$root/server.log", 'w']], $pipes);
    sleep(1);
    $url = 'http://127.0.0.1:' . PORT . '/download.php';
    check(output("curl -s -o /dev/null -w '%{http_code}' $url") === '405', 'only POST is answered');
    $payload = ['destination' => $dest, 'password' => PASSWORD, 'snapshot' => 'abcdef12'];
    file_put_contents("$root/bad", json_encode($payload));
    check(str_ends_with(output("curl -s -w '%{http_code}' --data-urlencode payload@$root/bad $url"), '500'), 'a backup that does not exist is an error, not a file');
    $payload['snapshot'] = $run['destinations'][$dest['id']]['manifest'];
    file_put_contents("$root/good", json_encode($payload));
    output("curl -s --fail -D $root/headers -o $root/flash.zip --data-urlencode payload@$root/good $url");
    $headers = (string) file_get_contents("$root/headers");
    preg_match('/filename="([^"]+)"/', $headers, $name);
    preg_match('/Content-Length: (\d+)/i', $headers, $length);
    echo '  ' . ($name[1] ?? '?') . "\n";
    check((int) ($length[1] ?? 0) === filesize("$root/flash.zip"), 'the size matches the one announced');
    output("unzip -tq $root/flash.zip");
    check(true, 'unzip finds no errors');
    foreach (['bzimage', 'bzroot', 'config/super.dat', 'syslinux/syslinux.cfg', 'EFI/boot/bootx64.efi'] as $file) {
        check(output("unzip -p $root/flash.zip $file | sha256sum") === output("sha256sum < /boot/$file"), "$file is the same as on the stick");
    }
    check(preg_match('#^(previous/|\.git)#m', output("unzip -Z1 $root/flash.zip")) === 0, 'the previous version and hidden files are left out');
    echo "ALL GOOD\n";
} catch (Throwable $e) {
    $failed = true;
    echo $e->getMessage() . "\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
    }
    try {
        $restic->forgetSnapshots(array_column($restic->snapshots(), 'id'));
        $restic->prune();
    } catch (Throwable $e) {
        echo 'The test data could not be removed from the storage: ' . $e->getMessage() . "\n";
    }
    exec('rm -rf ' . escapeshellarg($root));
}
exit($failed ? 1 : 0);
