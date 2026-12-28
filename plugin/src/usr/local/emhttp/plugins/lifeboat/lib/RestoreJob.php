<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ContainerHost;
use Lifeboat\System\VmHost;
use RuntimeException;
use Throwable;

/**
 * Restores items from one backup run: settings first (containers need their
 * templates), then networks, containers in start order, and virtual machines.
 */
final class RestoreJob
{
    /**
     * Groups of flash-drive settings that can be restored separately.
     * Paths are relative to the flash config folder.
     */
    public const FLASH_CATEGORIES = [
        'docker_templates' => ['label' => 'Docker templates', 'default' => true, 'paths' => ['plugins/dockerMan/templates-user'],
            'help' => 'Needed to recreate containers.'],
        'shares' => ['label' => 'Share settings', 'default' => true, 'paths' => ['shares'],
            'help' => 'Takes effect after the array is restarted.'],
        'user_scripts' => ['label' => 'User scripts', 'default' => true, 'paths' => ['plugins/user.scripts'],
            'help' => 'Scripts and schedules from the User Scripts plugin.'],
        'plugins' => ['label' => 'Plugins and their settings', 'default' => false, 'paths' => ['plugins'],
            'help' => 'Plugins are installed at the next reboot.'],
        'users' => ['label' => 'Users, passwords and SSH keys', 'default' => false, 'paths' => ['passwd', 'shadow', 'smbpasswd', 'ssh'],
            'help' => 'Replaces the current logins. Takes effect after a reboot.'],
        'system' => ['label' => 'Network and system settings', 'default' => false,
            'paths' => ['ident.cfg', 'network.cfg', 'network-rules.cfg', 'docker.cfg', 'domain.cfg', 'share.cfg', 'go', 'smb-extra.conf'],
            'help' => 'Only for a replacement server with the same hardware layout. Takes effect after a reboot.'],
    ];

    /** @var (callable():bool) */
    private $cancelled;
    private readonly Journal $journal;
    /** @var list<string> virtual machines registered during this restore */
    private array $registered = [];

    /**
     * @param callable():bool $cancelled
     */
    public function __construct(
        private readonly Paths $paths,
        private readonly ContainerHost $containers,
        private readonly VmHost $vms,
        private readonly JobState $state,
        callable $cancelled,
    ) {
        $this->cancelled = $cancelled;
        $this->journal = new Journal($paths);
    }

    /**
     * @param array<string,mixed> $manifest parsed manifest of the run to restore
     * @param array{items:list<string>,keepPrevious?:bool,flashCategories?:list<string>,adoptConfig?:bool} $request
     * @return array<string,mixed> the run record for the history
     */
    public function run(Restic $restic, array $manifest, array $request, string $runId): array
    {
        $run = ['id' => $runId, 'type' => 'restore', 'trigger' => 'manual', 'started' => time(), 'finished' => null,
            'status' => 'success', 'message' => '', 'items' => [], 'source' => (string) ($manifest['runId'] ?? '')];
        $wanted = array_flip($request['items']);
        $keepPrevious = !empty($request['keepPrevious']);
        $stamp = date('Ymd-His');
        $stage = $this->paths->scratchDir . '/restore-' . $stamp;

        $byId = [];
        foreach ($manifest['items'] as $item) {
            $byId[(string) $item['id']] = $item;
        }
        $order = $this->order($manifest, array_keys(array_intersect_key($byId, $wanted)));
        $adopt = !empty($request['adoptConfig']) && isset($byId['flash']);
        $total = count($order) + ($adopt && !isset($wanted['flash']) ? 1 : 0);
        $index = 0;

        try {
            $needsNetworks = false;
            foreach ($order as $id) {
                $needsNetworks = $needsNetworks || $byId[$id]['type'] === 'container';
            }
            if ($needsNetworks) {
                $this->restoreNetworks($manifest['networks']);
            }
            foreach ($order as $id) {
                if (($this->cancelled)()) {
                    break;
                }
                $item = $byId[$id];
                $index++;
                $this->state->step("Restoring {$item['name']}", $index, $total);
                $record = ['id' => $id, 'name' => $item['name'], 'status' => 'success', 'message' => ''];
                try {
                    $record['message'] = match ($item['type']) {
                        'flash' => $this->restoreFlash($restic, $item, $stage, (array) ($request['flashCategories'] ?? []), $adopt),
                        'vms' => $this->restoreVms($restic, $item, $stage),
                        'container' => $this->restoreContainer($restic, $item, $manifest, $keepPrevious, $stamp),
                        'folder' => $this->restoreFolder($restic, $item, $keepPrevious, $stamp),
                        'vm' => $this->restoreVm($restic, $item, $keepPrevious, $stamp, $stage),
                        default => throw new RuntimeException('Unknown kind of item.'),
                    };
                } catch (Throwable $e) {
                    $record['status'] = 'failed';
                    $record['message'] = $e->getMessage();
                    $this->state->log("{$item['name']}: {$e->getMessage()}");
                }
                $run['items'][] = $record;
            }
            if ($adopt && !isset($wanted['flash']) && !($this->cancelled)()) {
                $this->state->step('Restoring Lifeboat settings', ++$index, $total);
                $record = ['id' => 'lifeboat', 'name' => 'Lifeboat settings', 'status' => 'success', 'message' => ''];
                try {
                    $this->restoreFlash($restic, $byId['flash'], $stage, [], true);
                } catch (Throwable $e) {
                    $record['status'] = 'failed';
                    $record['message'] = $e->getMessage();
                    $this->state->log("Lifeboat settings: {$e->getMessage()}");
                }
                $run['items'][] = $record;
            }
        } finally {
            Files::removeTree($stage);
        }

        $failed = count(array_filter($run['items'], static fn (array $i): bool => $i['status'] === 'failed'));
        $run['finished'] = time();
        if (($this->cancelled)()) {
            $run['status'] = 'cancelled';
            $run['message'] = 'Cancelled part way through.';
        } elseif ($run['items'] === []) {
            $run['status'] = 'failed';
            $run['message'] = 'Nothing was selected to restore.';
        } elseif ($failed > 0) {
            $run['status'] = $failed === count($run['items']) ? 'failed' : 'warning';
            $run['message'] = "$failed of " . count($run['items']) . ' items could not be restored.';
        } else {
            $run['message'] = 'Restore finished: ' . count($run['items']) . ' item' . (count($run['items']) === 1 ? '' : 's') . ' restored.';
        }
        return $run;
    }

    /**
     * Settings first, then containers in Unraid's start order, then the rest.
     *
     * @param array<string,mixed> $manifest
     * @param list<string>        $ids
     * @return list<string>
     */
    private function order(array $manifest, array $ids): array
    {
        $rank = array_flip(array_map(static fn (string $n): string => 'container:' . $n, $manifest['autostart']));
        usort($ids, static function (string $a, string $b) use ($rank): int {
            $weight = static fn (string $id): array => match (true) {
                $id === 'flash' => [0, 0, $id],
                str_starts_with($id, 'container:') => [1, $rank[$id] ?? PHP_INT_MAX, strtolower($id)],
                str_starts_with($id, 'folder:') => [2, 0, $id],
                str_starts_with($id, 'vm:') => [4, 0, strtolower($id)], // after the definitions, which bring the UEFI settings
                default => [3, 0, $id],
            };
            return $weight($a) <=> $weight($b);
        });
        return $ids;
    }

    /**
     * @param list<array<string,mixed>> $networks
     */
    private function restoreNetworks(array $networks): void
    {
        if ($networks === []) {
            return;
        }
        $existing = array_column($this->containers->networks(), 'name');
        foreach ($networks as $network) {
            if (in_array($network['name'], $existing, true)) {
                continue;
            }
            try {
                $this->state->log("Creating Docker network {$network['name']}");
                $this->containers->createNetwork([
                    'name' => (string) $network['name'], 'driver' => (string) ($network['driver'] ?? 'bridge'),
                    'subnet' => (string) ($network['subnet'] ?? ''), 'gateway' => (string) ($network['gateway'] ?? ''),
                ]);
            } catch (Throwable $e) {
                $this->state->log("Network {$network['name']} could not be created: {$e->getMessage()}");
            }
        }
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,mixed> $manifest
     */
    private function restoreContainer(Restic $restic, array $item, array $manifest, bool $keepPrevious, string $stamp): string
    {
        $name = (string) $item['name'];
        $live = [];
        foreach ($this->containers->containers() as $c) {
            $live[$c['name']] = $c;
        }
        $exists = isset($live[$name]);
        // A container that keeps nothing outside itself has only its image in the backup.
        $dataless = (array) $item['paths'] === [];
        if ($dataless && $exists) {
            return 'This container keeps no data outside itself, and it is on this server, so there was nothing to put back.';
        }
        $wasRunning = $exists && $live[$name]['running'];
        if ($wasRunning && $restic->host() !== '' && Inventory::isNameserver($live[$name]['ip'], $this->paths->resolvConf)) {
            throw new RuntimeException("$name provides this server's DNS, and its backup cannot be downloaded while it is stopped. "
                . 'Set another DNS server under Settings, Network Settings for the moment, then restore it again.');
        }
        if ($wasRunning) {
            $this->state->log("Stopping $name");
            $this->journal->stopped($name);
            $this->containers->stop($name, 60);
        }

        try {
            $notes = $dataless ? [] : $this->replacePaths($restic, $item, $name, $wasRunning, $keepPrevious, $stamp);
        } catch (Throwable $e) {
            if ($wasRunning) {
                $this->safeStart($name);
            }
            throw $e;
        }
        if (!$exists && ($this->cancelled)()) {
            throw new RuntimeException('Cancelled before the container was created again.' . ($dataless ? '' : ' Its data is back.'));
        }

        if (!$exists) {
            $template = $this->paths->templatesDir . '/my-' . $name . '.xml';
            $xml = (string) ($item['container']['templateXml'] ?? '');
            if (!is_file($template) && $xml !== '') {
                Files::ensureDir($this->paths->templatesDir, 0755);
                Files::writeAtomic($template, $xml, 0644);
            }
            $image = (string) ($item['container']['image'] ?? '');
            if ((string) ($item['imageSnapshot'] ?? '') !== '' && !$this->containers->hasImage($image)) {
                // The saved image is the one the container ran, so it is preferred to downloading whatever is current.
                $this->state->log("Loading the saved image of $name");
                try {
                    $restic->pipe((string) $item['imageSnapshot'], '/' . BackupJob::IMAGE_FILE, $this->containers->loadImageCommand());
                    // It was saved by its id, so it may come back without its name.
                    $this->containers->tagImage((string) ($item['container']['imageId'] ?? ''), $image);
                    $notes[] = $this->containers->hasImage($image)
                        ? 'Its image was loaded from the backup.'
                        : "Its image was loaded from the backup, but could not be given the name $image, so Docker will try to download it.";
                } catch (Throwable $e) {
                    $notes[] = 'Its saved image could not be loaded: ' . $e->getMessage();
                }
                if (($this->cancelled)()) {
                    throw new RuntimeException('Cancelled before the container was created again.' . ($dataless ? '' : ' Its data is back.'));
                }
            }
            $shouldRun = !empty($item['container']['running']);
            $spec = $item['container']['spec'] ?? null;
            if (!is_file($template) && is_array($spec)) {
                $this->state->log("Creating $name from its saved settings");
                try {
                    $this->containers->create($name, $spec);
                } catch (Throwable $e) {
                    throw new RuntimeException(trim(implode(' ', $notes) . ' ' . ($dataless ? 'The' : 'The data is back, but the')
                        . ' container could not be created from its saved settings: ' . $e->getMessage()));
                }
                if ($shouldRun) {
                    $this->safeStart($name);
                }
                $notes[] = 'The container has no Unraid template, so it was created again from its saved settings.';
                $lost = array_values(array_filter(array_map('strval', (array) ($spec['unsupported'] ?? []))));
                if ($lost !== []) {
                    $notes[] = 'These could not be saved and must be set again by hand: ' . implode('; ', $lost) . '.';
                }
                return implode(' ', $notes);
            }
            if (!is_file($template)) {
                $notes[] = ($dataless ? 'There' : 'The data is back, but there') . ' is no template to recreate the container from. Add it again from the Docker tab.';
                return implode(' ', $notes);
            }
            if ($shouldRun && in_array($name, $manifest['autostart'], true)) {
                $this->addAutostart($name);
            }
            $this->state->log("Creating $name from its template");
            $this->containers->recreate($name);
            // Unraid's rebuild script starts every container and stops those not set to autostart.
            if ($shouldRun) {
                $this->safeStart($name);
            }
            $notes[] = 'The container was recreated from its template.';
        } elseif ($wasRunning) {
            $this->state->log("Starting $name");
            $this->containers->start($name);
            $this->journal->started($name);
        }
        return implode(' ', $notes);
    }

    /**
     * Replaces an item's paths with the backed-up copy. The current data is moved
     * aside first, so the result is exact and a failure can be undone.
     * Each step is written to the journal before it happens, so a killed job can be undone later.
     *
     * @param array<string,mixed> $item
     * @param string              $key  the journal entry: a container name or an item id
     * @return list<string> notes for the user
     */
    private function replacePaths(Restic $restic, array $item, string $key, bool $wasRunning, bool $keepPrevious, string $stamp, bool $sparse = false): array
    {
        $paths = self::topLevel(array_values((array) $item['paths']));
        foreach ($paths as $path) {
            // Without its disk, a path under /mnt is in memory: restoring there would fill it.
            if (preg_match('#^(' . preg_quote($this->paths->mountRoot, '#') . '/[^/]+)/#', $path, $m) === 1 && !is_dir($m[1])) {
                throw new RuntimeException("{$m[1]} is not available on this server. Start the array, or create that pool, then restore again.");
            }
        }
        $moved = [];
        $created = [];
        try {
            foreach ($paths as $path) {
                if (!file_exists($path) && !is_link($path)) {
                    $created[] = $path;
                    $this->journal->restoring($key, $wasRunning, $moved, $created);
                    continue;
                }
                $aside = self::asideName($path, $stamp);
                $moved[$path] = $aside;
                $this->journal->restoring($key, $wasRunning, $moved, $created);
                if (!@rename($path, $aside)) {
                    unset($moved[$path]);
                    throw new RuntimeException("Could not move the current $path out of the way.");
                }
            }
            $restic->restore((string) $item['snapshot'], '/', [], false, fn (array $p) => $this->state->progress($p), $sparse);
        } catch (Throwable $e) {
            $failures = Journal::rollback($moved, $created);
            $this->journal->restored($key);
            throw new RuntimeException($e->getMessage() . ' ' . ($failures === [] ? 'The previous data was put back.' : implode(' ', $failures)));
        }
        $this->journal->restored($key);

        $excluded = (array) ($item['excludes'] ?? []) !== [] || !empty($item['partial']);
        if ($moved !== [] && ($keepPrevious || $excluded)) {
            // Anything excluded from the backup exists only in the previous copy, so that copy is never deleted.
            return [($excluded && !$keepPrevious ? 'This backup leaves some files out, so the previous data was kept' : 'The previous data was kept')
                . ' next to it, ending in .lifeboat-previous-' . $stamp . '.'];
        }
        foreach ($moved as $aside) {
            Files::removeTree($aside);
        }
        return [];
    }

    /**
     * @param array<string,mixed> $item
     */
    private function restoreFolder(Restic $restic, array $item, bool $keepPrevious, string $stamp): string
    {
        return implode(' ', $this->replacePaths($restic, $item, (string) $item['id'], false, $keepPrevious, $stamp));
    }

    /**
     * Puts a virtual machine's disks back. A running machine is shut down first:
     * its disks are about to be replaced, so nothing it is doing can be kept.
     *
     * @param array<string,mixed> $item
     */
    private function restoreVm(Restic $restic, array $item, bool $keepPrevious, string $stamp, string $stage): string
    {
        $name = (string) $item['name'];
        $key = (string) $item['id'];
        $saved = (array) ($item['vm'] ?? []);
        $defined = in_array($name, $this->vms->defined(), true);
        $wasRunning = $defined && $this->vms->running($name);
        // A machine registered earlier in this restore is new here, whatever the list says now.
        $fresh = !$defined || in_array($name, $this->registered, true);
        $this->refuseUnsafeVmRestore($name, $defined, $item, $saved);
        try {
            if ($wasRunning) {
                // Journalled before the machine is touched, so a killed restore starts it again.
                $this->journal->restoring($key, true, [], []);
                $this->state->log("Shutting down $name");
                $this->vms->stop($name, 120);
            }
            $notes = $this->replacePaths($restic, $item, $key, $wasRunning, $keepPrevious, $stamp, true);
        } catch (Throwable $e) {
            $this->journal->restored($key);
            if ($wasRunning) {
                $this->safeStartVm($name);
            }
            throw $e;
        }

        if (!$defined) {
            $xml = (string) ($saved['xml'] ?? '');
            if ($xml === '') {
                $notes[] = 'The disks are back, but the machine\'s settings were not in the backup. Add it again from the VMs tab and point it at these disks.';
                return implode(' ', $notes);
            }
            if (preg_match('#<name>([^<]*)</name>#', $xml, $m) !== 1 || html_entity_decode($m[1], ENT_QUOTES | ENT_XML1) !== $name) {
                $notes[] = 'The disks are back, but the saved settings belong to a machine with another name, so it was not registered.';
                return implode(' ', $notes);
            }
            Files::ensureDir($stage);
            $file = $stage . '/vm-' . bin2hex(random_bytes(4)) . '.xml';
            Files::writeAtomic($file, $xml);
            $this->vms->define($file);
            $this->state->log("Registered virtual machine $name");
            $notes[] = 'The virtual machine was registered again.';
        }
        if ($fresh) {
            if (!empty($saved['autostart'])) {
                try {
                    $this->vms->setAutostart($name, true);
                } catch (Throwable $e) {
                    $this->state->log("$name: {$e->getMessage()}");
                }
            }
            if (!empty($saved['running']) && !$this->safeStartVm($name)) {
                $notes[] = 'It could not be started; see the details.';
            }
            return implode(' ', $notes);
        }

        if ($wasRunning) {
            // Back in the journal until it runs again, so a restore killed right here still starts it.
            $this->journal->restoring($key, true, [], []);
            if (!$this->safeStartVm($name)) {
                $notes[] = 'It could not be started again; see the details.';
            }
            $this->journal->restored($key);
        }
        return implode(' ', $notes);
    }

    /**
     * Stops a restore that would put disks under a machine that no longer matches them.
     * Mixing a restored disk with snapshot files made after the backup destroys the machine's data.
     *
     * @param array<string,mixed> $item
     * @param array<mixed>        $saved the machine's entry in the manifest
     */
    private function refuseUnsafeVmRestore(string $name, bool $defined, array $item, array $saved): void
    {
        $paths = array_values(array_map('strval', (array) $item['paths']));
        if ($defined) {
            $wanted = array_values(array_map('strval', (array) ($saved['disks'] ?? [])));
            $current = [];
            foreach ($this->vms->disks($name) as $disk) {
                if ($disk['file']) {
                    $current[] = $disk['source'];
                    // A disk that is not there, as on a rebuilt server, has nothing to be mixed with.
                    foreach (is_file($disk['source']) ? $this->vms->chain($disk['source'], $disk['format']) : [] as $member) {
                        if (!in_array($member, $paths, true)) {
                            throw new RuntimeException("$name now depends on $member, which is not in this backup: its disks have changed since. "
                                . (str_ends_with($member, VmSnapshots::SUFFIX)
                                    ? 'Start the machine and wait a few minutes for Lifeboat to merge that snapshot, then restore again.'
                                    : 'Remove the machine\'s snapshots first, or delete the machine and restore it whole.'));
                        }
                    }
                }
            }
            sort($current);
            sort($wanted);
            if ($wanted !== [] && $current !== $wanted) {
                throw new RuntimeException("$name now uses different disk files (" . implode(', ', $current) . ') from the ones in this backup ('
                    . implode(', ', $wanted) . '). Point it back at them, or delete the machine and restore it whole.');
            }
        }
        foreach ($this->vms->defined() as $other) {
            if ($other === $name || !$this->vms->running($other)) {
                continue;
            }
            foreach ($this->vms->disks($other) as $disk) {
                $uses = $disk['file'] && is_file($disk['source']) ? $this->vms->chain($disk['source'], $disk['format']) : [];
                if (array_intersect($uses, $paths) !== []) {
                    throw new RuntimeException("The running machine $other uses the same disk files. Shut it down first, then restore again.");
                }
            }
        }
    }

    private function safeStartVm(string $name): bool
    {
        try {
            $this->state->log("Starting $name");
            $this->vms->start($name);
            return true;
        } catch (Throwable $e) {
            $this->state->log("$name could not be started: {$e->getMessage()}");
            return false;
        }
    }

    /**
     * Drops folders that sit inside another folder in the list: moving the outer one covers them.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function topLevel(array $paths): array
    {
        $paths = array_values(array_unique(array_map(static fn (string $p): string => rtrim($p, '/'), $paths)));
        sort($paths);
        $out = [];
        foreach ($paths as $path) {
            foreach ($out as $kept) {
                if (str_starts_with($path, $kept . '/')) {
                    continue 2;
                }
            }
            $out[] = $path;
        }
        return $out;
    }

    private static function asideName(string $path, string $stamp): string
    {
        $aside = $path . '.lifeboat-previous-' . $stamp;
        for ($n = 2; file_exists($aside) || is_link($aside); $n++) {
            $aside = $path . '.lifeboat-previous-' . $stamp . '-' . $n;
        }
        return $aside;
    }

    /**
     * @param array<string,mixed> $item
     * @param list<string>        $categories
     */
    private function restoreFlash(Restic $restic, array $item, string $stage, array $categories, bool $adoptConfig): string
    {
        $source = (string) $item['paths'][0];
        $stageFlash = $stage . '/flash';
        if (!is_dir($stageFlash)) {
            $restic->restore((string) $item['snapshot'], $stageFlash, [], false, fn (array $p) => $this->state->progress($p));
        }
        $root = $stageFlash . $source;
        if (!is_dir($root)) {
            throw new RuntimeException('The backup does not contain the Unraid settings.');
        }
        $done = [];
        foreach ($categories as $category) {
            $def = self::FLASH_CATEGORIES[$category] ?? null;
            if ($def === null) {
                continue;
            }
            foreach ($def['paths'] as $relative) {
                if (file_exists($root . '/' . $relative)) {
                    $this->copyFlash($root . '/' . $relative, $this->paths->flashConfig . '/' . $relative);
                }
            }
            $done[] = $def['label'];
            $this->state->log("Restored: {$def['label']}");
        }
        if ($adoptConfig) {
            $own = substr($this->paths->configDir, strlen($this->paths->flashConfig));
            foreach (['config.json', 'history.json', 'maintenance.json'] as $file) {
                if (is_file($root . $own . '/' . $file)) {
                    Files::copyTree($root . $own . '/' . $file, $this->paths->configDir . '/' . $file);
                }
            }
            $this->state->log('Restored: Lifeboat settings');
        }
        return $done === [] ? '' : 'Restored ' . implode(', ', $done) . '.';
    }

    /**
     * Copies restored settings onto the flash drive, never overwriting Lifeboat's own files.
     */
    private function copyFlash(string $from, string $to): void
    {
        if (rtrim($to, '/') === rtrim($this->paths->configDir, '/')) {
            return;
        }
        if (is_dir($from) && !is_link($from)) {
            Files::ensureDir($to, 0755);
            foreach (scandir($from) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->copyFlash($from . '/' . $entry, $to . '/' . $entry);
                }
            }
            return;
        }
        Files::copyTree($from, $to);
    }

    /**
     * @param array<string,mixed> $item
     */
    private function restoreVms(Restic $restic, array $item, string $stage): string
    {
        $source = (string) $item['paths'][0];
        $stageVms = $stage . '/vms';
        $restic->restore((string) $item['snapshot'], $stageVms, [], false, fn (array $p) => $this->state->progress($p));
        $root = $stageVms . $source;
        $defined = $this->vms->defined();
        $added = [];
        $skipped = [];
        foreach (glob($root . '/*.xml') ?: [] as $xml) {
            $name = basename($xml, '.xml');
            if (in_array($name, $defined, true)) {
                $skipped[] = $name;
                continue;
            }
            foreach (glob($root . '/nvram/*') ?: [] as $nvram) {
                $target = $this->paths->libvirtDir . '/nvram/' . basename($nvram);
                if (!file_exists($target)) {
                    Files::copyTree($nvram, $target);
                }
            }
            $this->vms->define($xml);
            $this->registered[] = $name;
            $added[] = $name;
            $this->state->log("Registered virtual machine $name");
        }
        $notes = [];
        if ($added !== []) {
            $notes[] = 'Registered: ' . implode(', ', $added) . '. Disks come back only for machines that were backed up themselves.';
        }
        if ($skipped !== []) {
            $notes[] = 'Already present, left unchanged: ' . implode(', ', $skipped) . '.';
        }
        return implode(' ', $notes);
    }

    private function addAutostart(string $name): void
    {
        $lines = @file($this->paths->autostartFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            if (strtok($line, ' ') === $name) {
                return;
            }
        }
        $lines[] = $name;
        if (is_dir(dirname($this->paths->autostartFile))) {
            Files::writeAtomic($this->paths->autostartFile, implode("\n", $lines) . "\n", 0644);
        }
    }

    private function safeStart(string $name): void
    {
        try {
            $this->containers->start($name);
            $this->journal->started($name);
        } catch (Throwable $e) {
            $this->state->log("$name could not be started: {$e->getMessage()}");
        }
    }
}
