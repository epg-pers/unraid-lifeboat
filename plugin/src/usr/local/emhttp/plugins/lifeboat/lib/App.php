<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ContainerHost;
use Lifeboat\System\DockerHost;
use Lifeboat\System\LibvirtHost;
use Lifeboat\System\Notifier;
use Lifeboat\System\ProcessRunner;
use Lifeboat\System\Runner;
use Lifeboat\System\UnraidNotifier;
use Lifeboat\System\VmHost;

/**
 * Wires the real system together. Tests build the same parts with fakes.
 */
final class App
{
    public readonly Paths $paths;
    public readonly Providers $providers;
    public readonly Config $config;
    public readonly Runner $runner;
    public readonly ContainerHost $containers;
    public readonly VmHost $vms;
    public readonly Notifier $notifier;
    public readonly Destinations $destinations;
    public readonly History $history;
    public readonly Usage $usage;
    public readonly FolderSizes $folderSizes;
    public readonly Schedule $schedule;
    public readonly Inventory $inventory;
    public readonly Maintenance $maintenance;
    public readonly Updater $updater;
    public readonly RestoreNotes $notes;

    /**
     * @param bool $cancellable true in the background worker, where pressing Cancel must stop the
     *                          backup engine. Docker, notifications and cron are never cancellable:
     *                          a cancelled job still has to start its containers again.
     */
    public function __construct(?Paths $paths = null, ?Runner $runner = null, ?ContainerHost $containers = null, ?VmHost $vms = null, ?Notifier $notifier = null, int $quickTimeout = 120, bool $cancellable = false, ?Runner $engineRunner = null)
    {
        $this->paths = $paths ?? new Paths();
        $this->providers = new Providers($this->paths->providersDir());
        $this->config = new Config($this->paths, $this->providers);
        $this->runner = $runner ?? new ProcessRunner();
        $engineRunner ??= $runner ?? new ProcessRunner($cancellable ? fn (): bool => is_file($this->paths->cancelFile()) : null);
        $this->containers = $containers ?? new DockerHost($this->runner);
        $this->vms = $vms ?? new LibvirtHost($this->runner);
        $this->notifier = $notifier ?? new UnraidNotifier($this->runner);
        $this->destinations = new Destinations($this->paths, $this->providers, $engineRunner, $quickTimeout);
        $this->notes = new RestoreNotes($this->paths, $this->providers, $this->runner);
        $this->history = new History($this->paths);
        $this->usage = new Usage($this->paths);
        $this->folderSizes = new FolderSizes($this->paths, $this->runner);
        $this->schedule = new Schedule($this->paths, $this->runner);
        $this->inventory = new Inventory($this->paths, $this->containers, $this->vms);
        $this->updater = new Updater($this->paths, $this->runner);
        $this->maintenance = new Maintenance($this->paths, $this->destinations, $this->history, $this->notifier);
    }

    public function cancelled(): bool
    {
        return is_file($this->paths->cancelFile());
    }
}
