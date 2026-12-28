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
    public readonly Schedule $schedule;
    public readonly Inventory $inventory;
    public readonly Maintenance $maintenance;

    public function __construct(?Paths $paths = null, ?Runner $runner = null, ?ContainerHost $containers = null, ?VmHost $vms = null, ?Notifier $notifier = null, int $quickTimeout = 120)
    {
        $this->paths = $paths ?? new Paths();
        $this->providers = new Providers($this->paths->providersDir());
        $this->config = new Config($this->paths, $this->providers);
        $this->runner = $runner ?? new ProcessRunner(fn (): bool => is_file($this->paths->cancelFile()));
        $this->containers = $containers ?? new DockerHost($this->runner);
        $this->vms = $vms ?? new LibvirtHost($this->runner);
        $this->notifier = $notifier ?? new UnraidNotifier($this->runner);
        $this->destinations = new Destinations($this->paths, $this->providers, $this->runner, $quickTimeout);
        $this->history = new History($this->paths);
        $this->schedule = new Schedule($this->paths, $this->runner);
        $this->inventory = new Inventory($this->paths, $this->containers);
        $this->maintenance = new Maintenance($this->paths, $this->destinations, $this->history, $this->notifier);
    }

    public function cancelled(): bool
    {
        return is_file($this->paths->cancelFile());
    }
}
