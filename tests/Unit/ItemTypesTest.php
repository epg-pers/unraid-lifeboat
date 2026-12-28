<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use InvalidArgumentException;
use Lifeboat\Config;
use Lifeboat\Inventory;
use Lifeboat\Manifest;
use Lifeboat\System\LibvirtHost;
use Lifeboat\Tests\Support\TestEnv;
use Lifeboat\VmSnapshots;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules for what may be named as an item: containers, machines and extra folders.
 */
final class ItemTypesTest extends TestCase
{
    /**
     * @return array<string,array{string,string}>
     */
    public static function validIds(): array
    {
        return [
            'flash' => ['flash', 'flash'],
            'definitions' => ['vms', 'vms'],
            'container' => ['container:plex-2', 'container'],
            'machine' => ['vm:HA-OS', 'vm'],
            'machine with spaces' => ['vm:Windows 11 (work)', 'vm'],
            'folder' => ['folder:documents-2', 'folder'],
        ];
    }

    #[DataProvider('validIds')]
    public function testKnowsEachKindOfItem(string $id, string $type): void
    {
        self::assertSame($type, Config::itemType($id));
    }

    /**
     * @return array<string,array{string}>
     */
    public static function invalidIds(): array
    {
        return [
            'unknown kind' => ['disk:sda'],
            'flash with a name' => ['flash:x'],
            'machine without a name' => ['vm:'],
            'machine with a comma' => ['vm:a,item=flash'],
            'machine with a slash' => ['vm:../x'],
            'folder with a path for an id' => ['folder:/mnt/user/x'],
            'container with a space' => ['container:a b'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidIds')]
    public function testRefusesAnythingElse(string $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        Config::itemType($id);
    }

    public function testAnExtraFolderMustSitInsideAShare(): void
    {
        self::assertSame('/mnt/user/documents', Config::cleanFolder('/mnt/user/documents/'));
        foreach (['/mnt', '/mnt/user', '/boot/config', '/etc/passwd', '/mnt/user/../../etc', 'relative/path'] as $bad) {
            try {
                Config::cleanFolder($bad);
                self::fail("$bad should have been refused");
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testSavedItemsKeepOnlyWhatEachKindNeeds(): void
    {
        $env = new TestEnv();
        try {
            $root = $env->paths->mountRoot;
            $clean = $env->app->config->validate(['items' => [
                'vm:HA-OS' => ['enabled' => true, 'paths' => ['/etc/shadow']],
                'folder:docs' => ['enabled' => true, 'paths' => ["$root/user/docs/"], 'name' => "  My\tdocs  "],
                'folder:plain' => ['enabled' => false, 'paths' => ["$root/user/plain"]],
            ]]);
            self::assertSame([], $clean['items']['vm:HA-OS']['paths'], 'a machine\'s paths are never taken from the request');
            self::assertSame(["$root/user/docs"], $clean['items']['folder:docs']['paths']);
            self::assertSame('Mydocs', $clean['items']['folder:docs']['name']);
            self::assertSame('plain', $clean['items']['folder:plain']['name']);

            foreach ([['paths' => []], ['paths' => ["$root/user/a", "$root/user/b"]], ['paths' => ['/etc']]] as $bad) {
                try {
                    $env->app->config->validate(['items' => ['folder:x' => $bad]]);
                    self::fail('an extra folder needs exactly one path inside a share');
                } catch (InvalidArgumentException $e) {
                    self::assertNotSame('', $e->getMessage());
                }
            }
        } finally {
            $env->cleanup();
        }
    }

    public function testAManifestCannotSmuggleInABadMachineOrFolder(): void
    {
        $snap = 'abcdef01';
        $parsed = Manifest::parse((string) json_encode(['version' => 1, 'items' => [
            ['type' => 'vm', 'name' => 'HA-OS', 'snapshot' => $snap, 'paths' => ['/mnt/disk1/domains/ha/vdisk1.img'], 'vm' => ['xml' => '<domain/>']],
            ['type' => 'vm', 'name' => 'bad,name', 'snapshot' => $snap, 'paths' => []],
            ['type' => 'folder', 'id' => 'folder:docs', 'name' => 'Docs', 'snapshot' => $snap, 'paths' => ['/mnt/user/docs']],
            ['type' => 'folder', 'id' => 'container:plex', 'name' => 'Docs', 'snapshot' => $snap, 'paths' => ['/mnt/user/docs']],
            ['type' => 'folder', 'name' => 'no id', 'snapshot' => $snap, 'paths' => ['/mnt/user/docs']],
        ]]));
        self::assertSame(['vm:HA-OS', 'folder:docs'], array_column($parsed['items'], 'id'));

        $this->expectException(InvalidArgumentException::class);
        Manifest::parse((string) json_encode(['version' => 1, 'items' => [
            ['type' => 'folder', 'id' => 'folder:etc', 'name' => 'etc', 'snapshot' => $snap, 'paths' => ['/etc']],
        ]]));
    }

    public function testReadsTheDiskTableIncludingNamesWithSpaces(): void
    {
        $table = " Type    Device   Target   Source\n"
            . "---------------------------------------------------\n"
            . " file    disk     hdc      /mnt/user/domains/Windows 11/vdisk1.img\n"
            . " file    cdrom    hda      /mnt/user/isos/virtio-win.iso\n"
            . " block   disk     hdd      /dev/disk/by-id/ata-WDC_123\n"
            . " file    cdrom    hdb      -\n\n";
        self::assertSame([
            ['target' => 'hdc', 'source' => '/mnt/user/domains/Windows 11/vdisk1.img', 'file' => true],
            ['target' => 'hdd', 'source' => '/dev/disk/by-id/ata-WDC_123', 'file' => false],
        ], LibvirtHost::parseDisks($table));
    }

    public function testFindsTheUefiSettingsFile(): void
    {
        self::assertSame(
            '/etc/libvirt/qemu/nvram/a&b_VARS-pure-efi.fd',
            VmSnapshots::nvram("<domain><os><loader readonly='yes'>/x</loader><nvram format='raw'>/etc/libvirt/qemu/nvram/a&amp;b_VARS-pure-efi.fd</nvram></os></domain>")
        );
        self::assertSame('', VmSnapshots::nvram('<domain><os><type>hvm</type></os></domain>'));
    }

    public function testKnowsWhichAddressThisServerUsesForDns(): void
    {
        $file = sys_get_temp_dir() . '/lifeboat-resolv-' . bin2hex(random_bytes(4));
        file_put_contents($file, "# Generated by dhcpcd\ndomain localdomain\nnameserver 192.168.1.5\n nameserver 1.1.1.1 \n#nameserver 9.9.9.9\n");
        try {
            self::assertTrue(Inventory::isNameserver('192.168.1.5', $file));
            self::assertTrue(Inventory::isNameserver('1.1.1.1', $file));
            self::assertFalse(Inventory::isNameserver('9.9.9.9', $file));
            self::assertFalse(Inventory::isNameserver('192.168.1.50', $file));
            self::assertFalse(Inventory::isNameserver('', $file));
            self::assertFalse(Inventory::isNameserver('192.168.1.5', $file . '.missing'));
        } finally {
            unlink($file);
        }
    }

    public function testListsMachinesWithTheirSizeAndNeverTicksThemByDefault(): void
    {
        $env = new TestEnv();
        try {
            $env->machine('HA-OS', str_repeat('x', 4096));
            $env->vms->add('diskless', []);
            $env->vms->add('bad,name', ['hdc' => '/nowhere']);
            $byId = array_column($env->app->inventory->items()['items'], null, 'id');
            self::assertSame(4096, $byId['vm:HA-OS']['sizeBytes']);
            self::assertTrue($byId['vm:HA-OS']['running']);
            self::assertFalse($byId['vm:HA-OS']['recommended']);
            self::assertArrayNotHasKey('vm:diskless', $byId);
            self::assertArrayNotHasKey('vm:bad,name', $byId);
        } finally {
            $env->cleanup();
        }
    }
}
