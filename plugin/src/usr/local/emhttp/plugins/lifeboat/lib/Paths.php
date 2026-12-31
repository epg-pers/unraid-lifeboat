<?php

declare(strict_types=1);

namespace Lifeboat;

/**
 * Every filesystem location Lifeboat touches, in one place so tests can redirect them.
 */
final class Paths
{
    public function __construct(
        public readonly string $configDir = '/boot/config/plugins/lifeboat',
        public readonly string $stateDir = '/var/lib/lifeboat',
        public readonly string $logDir = '/var/log/lifeboat',
        public readonly string $flashConfig = '/boot/config',
        public readonly string $templatesDir = '/boot/config/plugins/dockerMan/templates-user',
        public readonly string $libvirtDir = '/etc/libvirt/qemu',
        public readonly string $resticBin = '/usr/local/sbin/lifeboat-restic',
        public readonly string $pluginDir = '/usr/local/emhttp/plugins/lifeboat',
        public readonly string $scratchDir = '/tmp/lifeboat',
        public readonly string $autostartFile = '/var/lib/docker/unraid-autostart',
        public readonly string $mountRoot = '/mnt',
        public readonly string $resolvConf = '/etc/resolv.conf',
        public readonly string $zipBin = '/usr/bin/zip',
    ) {
    }

    /** The top of the flash drive. */
    public function flashRoot(): string
    {
        return dirname($this->flashConfig);
    }

    public function configFile(): string
    {
        return $this->configDir . '/config.json';
    }

    public function historyFile(): string
    {
        return $this->configDir . '/history.json';
    }

    public function maintenanceFile(): string
    {
        return $this->configDir . '/maintenance.json';
    }

    public function cronFile(): string
    {
        return $this->configDir . '/lifeboat.cron';
    }

    public function jobFile(): string
    {
        return $this->stateDir . '/job.json';
    }

    public function lockFile(): string
    {
        return $this->stateDir . '/job.lock';
    }

    public function cancelFile(): string
    {
        return $this->stateDir . '/cancel';
    }

    public function cacheDir(): string
    {
        return $this->scratchDir . '/cache';
    }

    public function providersDir(): string
    {
        return $this->pluginDir . '/providers';
    }

    public function version(): string
    {
        $file = $this->pluginDir . '/VERSION';
        return is_file($file) ? trim((string) file_get_contents($file)) : 'dev';
    }
}
