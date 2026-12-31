<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Support;

use Lifeboat\App;
use Lifeboat\Files;
use Lifeboat\Paths;
use Lifeboat\System\ProcessRunner;

/**
 * A throwaway copy of the folders Lifeboat uses, with fake Docker and VMs
 * but the real restic binary.
 */
final class TestEnv
{
    public readonly string $root;
    public readonly Paths $paths;
    public readonly FakeContainers $containers;
    public readonly FakeVms $vms;
    public readonly FakeNotifier $notifier;
    public readonly FlakyRunner $runner;
    public readonly App $app;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/lifeboat-test-' . bin2hex(random_bytes(5));
        $plugin = dirname(__DIR__, 2) . '/plugin/src/usr/local/emhttp/plugins/lifeboat';
        $this->paths = new Paths(
            configDir: $this->root . '/flash/config/plugins/lifeboat',
            stateDir: $this->root . '/state',
            logDir: $this->root . '/log',
            flashConfig: $this->root . '/flash/config',
            templatesDir: $this->root . '/flash/config/plugins/dockerMan/templates-user',
            libvirtDir: $this->root . '/libvirt/qemu',
            resticBin: self::restic(),
            pluginDir: $plugin,
            scratchDir: $this->root . '/scratch',
            autostartFile: $this->root . '/docker/unraid-autostart',
            mountRoot: $this->root . '/mnt',
            resolvConf: $this->root . '/resolv.conf',
            zipBin: $this->root . '/zip',
        );
        foreach ([$this->paths->configDir, $this->paths->templatesDir, $this->paths->libvirtDir . '/nvram', $this->root . '/docker', $this->root . '/appdata', $this->root . '/mnt/user/domains'] as $dir) {
            Files::ensureDir($dir, 0755);
        }
        $this->containers = new FakeContainers();
        $this->containers->imageDir = $this->root;
        $this->vms = new FakeVms();
        $this->notifier = new FakeNotifier();
        $this->runner = new FlakyRunner(new ProcessRunner(fn (): bool => is_file($this->paths->cancelFile())));
        $this->app = new App($this->paths, $this->runner, $this->containers, $this->vms, $this->notifier, 8);
    }

    public static function restic(): string
    {
        $fromEnv = getenv('LIFEBOAT_RESTIC');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }
        foreach (explode(':', (string) getenv('PATH')) as $dir) {
            if (is_executable($dir . '/restic')) {
                return $dir . '/restic';
            }
        }
        return '';
    }

    /**
     * Creates a container with one data folder holding the given files.
     *
     * @param array<string,string> $files relative path => content
     */
    public function container(string $name, array $files, bool $running = true): string
    {
        $dir = $this->root . '/appdata/' . $name;
        foreach ($files as $relative => $content) {
            Files::ensureDir(dirname($dir . '/' . $relative), 0755);
            file_put_contents($dir . '/' . $relative, $content);
        }
        $this->containers->add($name, [$dir], $running);
        file_put_contents($this->paths->templatesDir . "/my-$name.xml", "<Container><Name>$name</Name></Container>");
        return $dir;
    }

    /**
     * Puts Unraid's own files on the pretend flash drive, and a stand-in for the zip program that
     * packs what it is given with tar, so the tests do not depend on zip being installed.
     */
    public function flashDrive(): void
    {
        $root = $this->paths->flashRoot();
        foreach (['bzimage' => 'the kernel', 'syslinux/syslinux.cfg' => 'append pci=noaer', 'config/ident.cfg' => 'NAME="tower"',
            'previous/bzimage' => 'the old kernel', 'prev/bzimage' => 'an older kernel', '.git/config' => 'hidden'] as $relative => $content) {
            Files::ensureDir(dirname($root . '/' . $relative), 0755);
            file_put_contents($root . '/' . $relative, $content);
        }
        file_put_contents($this->paths->zipBin, "#!/bin/sh\n[ \"$1 $2 $3\" = '-qr - --' ] || exit 9\nshift 3\nexec tar -cf - \"$@\"\n");
        chmod($this->paths->zipBin, 0755);
    }

    /**
     * Creates a virtual machine with one disk image and a UEFI settings file.
     *
     * @return array{disk:string,nvram:string}
     */
    public function machine(string $name, string $content, bool $running = true, bool $agent = true): array
    {
        $disk = $this->root . "/mnt/user/domains/$name/vdisk1.img";
        Files::ensureDir(dirname($disk), 0755);
        file_put_contents($disk, $content);
        $nvram = $this->paths->libvirtDir . "/nvram/$name-VARS.fd";
        file_put_contents($nvram, "nvram of $name");
        $this->vms->add($name, ['hdc' => $disk], $running, $nvram, $agent);
        return ['disk' => $disk, 'nvram' => $nvram];
    }

    /**
     * A complete, valid configuration backing up the given items to a local folder.
     *
     * @param array<string,array<string,mixed>> $items
     * @return array<string,mixed>
     */
    public function config(array $items, string $password = 'correct horse battery'): array
    {
        return $this->app->config->save([
            'setupComplete' => true,
            'password' => $password,
            'destinations' => [['id' => 'local', 'name' => 'Local', 'provider' => 'local', 'settings' => ['path' => $this->root . '/repo']]],
            'items' => $items,
        ]);
    }

    /**
     * @return array<string,string> relative path => content, for comparing folders
     */
    public static function snapshot(string $dir): array
    {
        $out = [];
        if (!is_dir($dir)) {
            return $out;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $out[substr((string) $file->getPathname(), strlen($dir) + 1)] = (string) file_get_contents((string) $file->getPathname());
            }
        }
        ksort($out);
        return $out;
    }

    public function cleanup(): void
    {
        Files::removeTree($this->root);
    }
}
