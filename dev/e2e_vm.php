<?php

declare(strict_types=1);

/*
 * End-to-end test of virtual machine backup against real libvirt, on an Unraid server.
 *
 * Creates a tiny throwaway machine, backs it up while it runs, destroys it,
 * restores it and compares the disk bit for bit. It also proves that a snapshot
 * left behind by a killed backup, or by a reboot, is merged afterwards.
 *
 * It uses its own settings, state and storage under /tmp, so the installed
 * Lifeboat and its backups are not touched. Run it on the server:
 *
 *   php dev/e2e_vm.php
 */

use Lifeboat\App;
use Lifeboat\BackupJob;
use Lifeboat\Files;
use Lifeboat\JobState;
use Lifeboat\Journal;
use Lifeboat\Manifest;
use Lifeboat\Paths;
use Lifeboat\Restic;
use Lifeboat\RestoreJob;
use Lifeboat\VmSnapshots;

$plugin = dirname(__DIR__) . '/plugin/src/usr/local/emhttp/plugins/lifeboat';
require $plugin . '/lib/autoload.php';

const VM = 'lifeboat-e2e-vm';
$root = '/tmp/lifeboat-e2e-vm';
$disk = "$root/mnt/pool/domains/" . VM . '/vdisk1.qcow2';
$overlay = $disk . VmSnapshots::SUFFIX;
$reference = "$root/reference.qcow2";

function sh(string $command, bool $check = true): string
{
    exec($command . ' 2>&1', $out, $code);
    if ($check && $code !== 0) {
        throw new RuntimeException("$command failed: " . implode("\n", $out));
    }
    return trim(implode("\n", $out));
}

function step(string $text): void
{
    echo "\n== $text\n";
}

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException("FAILED: $what");
    }
    echo "  ok: $what\n";
}

function source(): string
{
    return preg_match('/\sdisk\s+hdc\s+(\S+)/', sh('virsh domblklist --details ' . VM), $m) === 1 ? $m[1] : '';
}

function qemuPid(): string
{
    return trim((string) @file_get_contents('/run/libvirt/qemu/' . VM . '.pid'));
}

function cleanup(string $root): void
{
    sh('virsh destroy ' . VM, false);
    sh('virsh undefine ' . VM, false);
    Files::removeTree($root);
}

cleanup($root);
$code = 0;
try {
    step('Create a throwaway machine with known data on its disk');
    Files::ensureDir(dirname($disk), 0755);
    sh('qemu-img create -f qcow2 ' . escapeshellarg($disk) . ' 64M');
    sh('qemu-io -c "write -P 0xab 0 2M" -c "write -P 0x17 40M 1M" ' . escapeshellarg($disk));
    copy($disk, $reference);
    $xml = "$root/vm.xml";
    file_put_contents($xml, '<domain type="kvm"><name>' . VM . '</name><memory unit="MiB">64</memory><vcpu>1</vcpu>'
        . '<os><type arch="x86_64" machine="q35">hvm</type></os><devices><emulator>/usr/local/sbin/qemu</emulator>'
        . '<disk type="file" device="disk"><driver name="qemu" type="qcow2"/><source file="' . $disk . '"/><target dev="hdc" bus="virtio"/></disk>'
        . '</devices></domain>');
    sh("virsh define $xml");
    sh('virsh start ' . VM);
    $pid = qemuPid();
    check($pid !== '' && source() === $disk, 'machine is running on its disk');

    $paths = new Paths(configDir: "$root/config", stateDir: "$root/state", logDir: "$root/log", flashConfig: "$root/flash",
        templatesDir: "$root/flash/templates", pluginDir: $plugin, scratchDir: "$root/scratch", mountRoot: "$root/mnt");
    $app = new App($paths);
    check(is_executable($paths->resticBin), 'backup engine is installed');
    $config = $app->config->save([
        'setupComplete' => true, 'password' => 'e2e-' . bin2hex(random_bytes(12)),
        'destinations' => [['id' => 'e2e', 'name' => 'E2E', 'provider' => 'local', 'settings' => ['path' => "$root/repo"]]],
        'items' => ['vm:' . VM => ['enabled' => true]],
    ]);
    $backup = static function () use ($app, $paths, $config): array {
        $id = JobState::newId('backup');
        $job = new BackupJob($paths, $app->destinations, $app->containers, new JobState($paths, 'backup', $id), static fn (): bool => false, $app->vms);
        return $job->run($config, $id, 'manual');
    };
    $restic = $app->destinations->restic($config['destinations'][0], (string) $config['password']);
    $restore = static function (array $request) use ($app, $paths, $restic): array {
        $manifests = $restic->snapshots([Restic::TAG, Restic::itemTag(Manifest::ITEM_ID)]);
        $manifest = Manifest::parse($restic->dump(end($manifests)['id'], '/' . Manifest::FILENAME), $paths->mountRoot);
        $id = JobState::newId('restore');
        $job = new RestoreJob($paths, $app->containers, $app->vms, new JobState($paths, 'restore', $id), static fn (): bool => false);
        return $job->run($restic, $manifest, $request, $id);
    };
    $journal = new Journal($paths);
    $snapshots = new VmSnapshots($app->vms, $journal, static function (string $line): void {
        echo "  log: $line\n";
    });
    $item = 'vm:' . VM;

    step('The server lists the machine');
    $listed = array_column($app->inventory->items()['items'], null, 'id')[$item] ?? null;
    check($listed !== null && $listed['running'] === true && $listed['sizeBytes'] > 0, 'listed as running with a size');

    step('Back up while it runs');
    $run = $backup();
    echo '  ' . $run['status'] . ': ' . $run['message'] . ' | ' . $run['items'][0]['message'] . "\n";
    check($run['status'] === 'success', 'backup succeeded');
    check(qemuPid() === $pid, 'the machine was never stopped (same process)');
    check(source() === $disk, 'it is back on its own disk');
    check(!file_exists($overlay), 'the temporary snapshot file is gone');
    check($journal->isEmpty(), 'nothing is left in the journal');
    check(sh('virsh snapshot-list --name ' . VM) === '', 'no snapshot appears in the machine\'s own list');

    step('Disaster: the machine and its disk are gone');
    sh('virsh destroy ' . VM);
    sh('virsh undefine ' . VM);
    Files::removeTree(dirname($disk));

    step('Restore');
    $result = $restore(['items' => [$item], 'keepPrevious' => false]);
    echo '  ' . $result['status'] . ': ' . $result['message'] . ' | ' . $result['items'][0]['message'] . "\n";
    check($result['status'] === 'success', 'restore succeeded');
    check(str_contains(sh('qemu-img compare -U ' . escapeshellarg($reference) . ' ' . escapeshellarg($disk)), 'identical'), 'the restored disk is identical to the original');
    check(trim(sh('virsh domstate ' . VM)) === 'running', 'the machine is registered and running again');
    $pid = qemuPid();

    step('A snapshot left by a killed backup is merged by the recovery pass');
    $frozen = $snapshots->freeze(VM);
    check(source() === $overlay && !$journal->isEmpty(), 'machine is on the snapshot and the journal knows');
    $report = $snapshots->recover();
    echo '  ' . implode(' ', $report) . "\n";
    check(source() === $disk && !file_exists($overlay) && $journal->isEmpty(), 'merged, removed and forgotten');

    step('A snapshot still in use after a reboot is merged by the next backup');
    $snapshots->freeze(VM);
    @unlink("$root/state/journal.json"); // the journal is in memory, so a reboot loses it
    check(source() === $overlay, 'machine is on the snapshot and nothing remembers why');
    $run = $backup();
    echo '  ' . $run['status'] . ': ' . $run['message'] . ' | ' . $run['items'][0]['message'] . "\n";
    check($run['status'] === 'success' && source() === $disk && !file_exists($overlay), 'the leftover was merged and the backup ran normally');
    check(qemuPid() === $pid, 'still never stopped');

    step('Restore over the running machine, keeping the current disk');
    $result = $restore(['items' => [$item], 'keepPrevious' => true]);
    echo '  ' . $result['status'] . ': ' . $result['message'] . ' | ' . $result['items'][0]['message'] . "\n";
    check($result['status'] === 'success', 'restore succeeded');
    check(count(glob($disk . '.lifeboat-previous-*') ?: []) === 1, 'the previous disk was kept beside it');
    check(trim(sh('virsh domstate ' . VM)) === 'running' && qemuPid() !== $pid, 'the machine was shut down and started again');
    check(str_contains(sh('qemu-img compare -U ' . escapeshellarg($reference) . ' ' . escapeshellarg($disk)), 'identical'), 'the disk is identical to the original');

    echo "\nVM END-TO-END TEST PASSED\n";
} catch (Throwable $e) {
    echo "\n" . $e->getMessage() . "\n";
    $code = 1;
} finally {
    step('Clean up');
    cleanup($root);
    echo "  done\n";
}
exit($code);
