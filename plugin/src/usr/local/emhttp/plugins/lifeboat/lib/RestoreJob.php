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
                default => [2, 0, $id],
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
        $paths = self::topLevel(array_values((array) $item['paths']));
        $live = [];
        foreach ($this->containers->containers() as $c) {
            $live[$c['name']] = $c;
        }
        $exists = isset($live[$name]);
        $wasRunning = $exists && $live[$name]['running'];
        if ($wasRunning) {
            $this->state->log("Stopping $name");
            $this->journal->stopped($name);
            $this->containers->stop($name, 60);
        }

        // Move current data aside so the restore is exact and can be rolled back.
        // Each step is written to the journal first, so a killed job can be undone later.
        $moved = [];
        $created = [];
        try {
            foreach ($paths as $path) {
                if (!file_exists($path) && !is_link($path)) {
                    $created[] = $path;
                    $this->journal->restoring($name, $wasRunning, $moved, $created);
                    continue;
                }
                $aside = self::asideName($path, $stamp);
                $moved[$path] = $aside;
                $this->journal->restoring($name, $wasRunning, $moved, $created);
                if (!@rename($path, $aside)) {
                    unset($moved[$path]);
                    throw new RuntimeException("Could not move the current $path out of the way.");
                }
            }
            $restic->restore((string) $item['snapshot'], '/', [], false, fn (array $p) => $this->state->progress($p));
        } catch (Throwable $e) {
            $failures = Journal::rollback($moved, $created);
            $this->journal->restored($name);
            if ($wasRunning) {
                $this->safeStart($name);
            }
            throw new RuntimeException($e->getMessage() . ' ' . ($failures === [] ? 'The previous data was put back.' : implode(' ', $failures)));
        }
        $this->journal->restored($name);

        $notes = [];
        $excluded = (array) ($item['excludes'] ?? []) !== [] || !empty($item['partial']);
        if ($moved !== [] && ($keepPrevious || $excluded)) {
            // Anything excluded from the backup exists only in the previous copy, so that copy is never deleted.
            $notes[] = ($excluded && !$keepPrevious ? 'This backup leaves some files out, so the previous data was kept' : 'The previous data was kept')
                . ' next to it, ending in .lifeboat-previous-' . $stamp . '.';
        } else {
            foreach ($moved as $aside) {
                Files::removeTree($aside);
            }
        }

        if (!$exists) {
            $template = $this->paths->templatesDir . '/my-' . $name . '.xml';
            $xml = (string) ($item['container']['templateXml'] ?? '');
            if (!is_file($template) && $xml !== '') {
                Files::ensureDir($this->paths->templatesDir, 0755);
                Files::writeAtomic($template, $xml, 0644);
            }
            if (!is_file($template)) {
                $notes[] = 'The data is back, but there is no template to recreate the container from. Add it again from the Docker tab.';
                return implode(' ', $notes);
            }
            $shouldRun = !empty($item['container']['running']);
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
            $added[] = $name;
            $this->state->log("Registered virtual machine $name");
        }
        $notes = [];
        if ($added !== []) {
            $notes[] = 'Registered: ' . implode(', ', $added) . '. Their virtual disks are not part of the backup.';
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
