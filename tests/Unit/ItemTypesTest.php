<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use InvalidArgumentException;
use Lifeboat\Config;
use Lifeboat\Inventory;
use Lifeboat\Manifest;
use Lifeboat\System\LibvirtHost;
use Lifeboat\System\ProcResult;
use Lifeboat\System\Runner;
use Lifeboat\Tests\Support\TestEnv;
use Lifeboat\VmSnapshots;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
            'whole flash drive' => ['flash-zip', 'flash-zip'],
            'definitions' => ['vms', 'vms'],
            'container' => ['container:plex-2', 'container'],
            'machine' => ['vm:linux-vm', 'vm'],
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
            'whole flash drive with a name' => ['flash-zip:x'],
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
                'vm:linux-vm' => ['enabled' => true, 'paths' => ['/etc/shadow']],
                'folder:docs' => ['enabled' => true, 'paths' => ["$root/user/docs/"], 'name' => "  My\tdocs  "],
                'folder:plain' => ['enabled' => false, 'paths' => ["$root/user/plain"]],
            ]]);
            self::assertSame([], $clean['items']['vm:linux-vm']['paths'], 'a machine\'s paths are never taken from the request');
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
            ['type' => 'vm', 'name' => 'linux-vm', 'snapshot' => $snap, 'paths' => ['/mnt/disk1/domains/ha/vdisk1.img'], 'vm' => ['xml' => '<domain/>']],
            ['type' => 'vm', 'name' => 'bad,name', 'snapshot' => $snap, 'paths' => []],
            ['type' => 'folder', 'id' => 'folder:docs', 'name' => 'Docs', 'snapshot' => $snap, 'paths' => ['/mnt/user/docs']],
            ['type' => 'folder', 'id' => 'container:plex', 'name' => 'Docs', 'snapshot' => $snap, 'paths' => ['/mnt/user/docs']],
            ['type' => 'folder', 'name' => 'no id', 'snapshot' => $snap, 'paths' => ['/mnt/user/docs']],
        ]]));
        self::assertSame(['vm:linux-vm', 'folder:docs'], array_column($parsed['items'], 'id'));

        $this->expectException(InvalidArgumentException::class);
        Manifest::parse((string) json_encode(['version' => 1, 'items' => [
            ['type' => 'folder', 'id' => 'folder:etc', 'name' => 'etc', 'snapshot' => $snap, 'paths' => ['/etc']],
        ]]));
    }

    public function testReadsDisksAndTheirFormatsFromTheDefinition(): void
    {
        $xml = "<domain type='kvm'><name>Windows 11</name><devices>"
            . "<disk type='file' device='disk'><driver name='qemu' type='raw' cache='writeback'/><source file='/mnt/user/domains/Windows 11/vdisk1.img' index='1'/><target dev='hdc' bus='virtio'/></disk>"
            . "<disk type='file' device='disk'><driver name='qemu' type='qcow2'/><source file='/mnt/user/domains/a,b &amp; c.qcow2'/><backingStore/><target dev='hdd' bus='virtio'/></disk>"
            . "<disk type='file' device='cdrom'><driver name='qemu' type='raw'/><source file='/mnt/user/isos/virtio-win.iso'/><target dev='hda' bus='sata'/></disk>"
            . "<disk type='block' device='disk'><driver name='qemu' type='raw'/><source dev='/dev/disk/by-id/ata-WDC_123'/><target dev='hde' bus='sata'/></disk>"
            . "<disk type='file' device='disk'><source file='/mnt/user/domains/nodriver.img'/><target dev='hdf'/></disk>"
            . "<disk type='file' device='cdrom'><target dev='hdb' bus='sata'/></disk>"
            . '</devices></domain>';
        self::assertSame([
            ['target' => 'hdc', 'source' => '/mnt/user/domains/Windows 11/vdisk1.img', 'file' => true, 'format' => 'raw'],
            ['target' => 'hdd', 'source' => '/mnt/user/domains/a,b & c.qcow2', 'file' => true, 'format' => 'qcow2'],
            ['target' => 'hde', 'source' => '/dev/disk/by-id/ata-WDC_123', 'file' => false, 'format' => 'raw'],
            ['target' => 'hdf', 'source' => '/mnt/user/domains/nodriver.img', 'file' => true, 'format' => 'raw'],
        ], LibvirtHost::parseDisks($xml));

        $this->expectException(RuntimeException::class);
        LibvirtHost::parseDisks('not a definition');
    }

    /**
     * @param list<array{0:string,1:int,2:string}> $script argument to look for => exit code and output, first match wins
     * @param list<list<string>>                   $ran
     */
    private static function scripted(array $script, array &$ran): Runner
    {
        return new class ($script, $ran) implements Runner {
            /**
             * @param list<array{0:string,1:int,2:string}> $script
             * @param list<list<string>>                   $ran
             */
            public function __construct(private readonly array $script, private array &$ran)
            {
            }

            public function run(array $argv, array $env = [], ?string $stdin = null, ?callable $onLine = null, int $timeout = 0, ?string $cwd = null, ?callable $onChunk = null): ProcResult
            {
                $this->ran[] = $argv;
                foreach ($this->script as [$needle, $code, $out]) {
                    // An option is matched as the last argument only, so "--pivot" means the blockjob call, not blockcommit.
                    if (str_starts_with($needle, '--') ? end($argv) === $needle : in_array($needle, $argv, true)) {
                        return new ProcResult($code, $out, $code === 0 ? '' : $out);
                    }
                }
                return new ProcResult(0, '', '');
            }
        };
    }

    public function testAnUnreadableListOfMachinesIsAnErrorNotAnEmptyList(): void
    {
        $ran = [];
        $host = new LibvirtHost(self::scripted([['list', 1, 'error: failed to connect to the hypervisor'], ['domstate', 1, 'error: timed out']], $ran));
        foreach ([fn () => $host->defined(), fn () => $host->running('ha')] as $call) {
            try {
                $call();
                self::fail('a failed command must not look like "no machines" or "not running"');
            } catch (RuntimeException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testTheImageFormatIsStatedNeverGuessed(): void
    {
        $ran = [];
        $file = sys_get_temp_dir() . '/lifeboat-img-' . bin2hex(random_bytes(4));
        file_put_contents($file, 'x');
        try {
            $host = new LibvirtHost(self::scripted([['qemu-img', 0, (string) json_encode([['filename' => $file]])]], $ran));
            self::assertSame([$file], $host->chain($file, 'raw'));
            self::assertSame(['qemu-img', 'info', '-U', '-f', 'raw', '--backing-chain', '--output=json', $file], $ran[0]);

            // An image claiming to depend on something that is not an ordinary file is refused.
            $host = new LibvirtHost(self::scripted([['qemu-img', 0, (string) json_encode([['filename' => $file], ['filename' => '/dev/sda']])]], $ran));
            $this->expectException(RuntimeException::class);
            $host->chain($file, 'qcow2');
        } finally {
            unlink($file);
        }
    }

    public function testAMergeLeftWaitingByAKilledCommandIsFinishedNotStartedAgain(): void
    {
        $ran = [];
        $host = new LibvirtHost(self::scripted([['--info', 0, 'Active Block Commit: [100 %]'], ['--pivot', 0, '']], $ran));
        $host->merge('ha', 'hdc', '/d.img');
        self::assertSame([['virsh', 'blockjob', 'ha', 'hdc', '--info'], ['virsh', 'blockjob', 'ha', 'hdc', '--pivot']], $ran);

        // If it cannot be finished it is dropped, and the merge starts afresh.
        $ran = [];
        $host = new LibvirtHost(self::scripted([['--info', 0, 'Block Commit: [ 40 %]'], ['--pivot', 1, 'error: not ready'], ['--abort', 0, '']], $ran));
        $host->merge('ha', 'hdc', '/d.img');
        self::assertSame(['--info', '--pivot', '--abort', '--wait'], array_map(static fn (array $argv): string => (string) end($argv), $ran));
        self::assertSame(['virsh', 'blockcommit', 'ha', 'hdc', '--base', '/d.img', '--active', '--pivot', '--wait'], $ran[3]);

        $ran = [];
        $host = new LibvirtHost(self::scripted([['--info', 0, 'No current block job for hdc']], $ran));
        $host->merge('ha', 'hdc', '/d.img');
        self::assertCount(2, $ran, 'with nothing waiting, the merge simply runs');
    }

    public function testNamesWithATrailingNewlineAreRefused(): void
    {
        foreach (["vm:ha\n", "container:plex\n", "folder:docs\n"] as $id) {
            try {
                Config::itemType($id);
                self::fail('a trailing newline slipped through');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('Unknown item', $e->getMessage());
            }
        }
    }

    public function testKnowsTheInternetHostOfADestination(): void
    {
        $env = new TestEnv();
        try {
            $cloud = $env->app->destinations->restic(['provider' => 's3', 'settings' => ['endpoint' => 'https://storage.example.test:9000', 'bucket' => 'b',
                'access_key_id' => 'k', 'secret_access_key' => 's']], 'pw');
            self::assertSame('storage.example.test', $cloud->host());
            $local = $env->app->destinations->restic(['provider' => 'local', 'settings' => ['path' => $env->root . '/repo']], 'pw');
            self::assertSame('', $local->host());
        } finally {
            $env->cleanup();
        }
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
            $env->machine('linux-vm', str_repeat('x', 4096));
            $env->vms->add('diskless', []);
            $env->vms->add('bad,name', ['hdc' => '/nowhere']);
            $byId = array_column($env->app->inventory->items()['items'], null, 'id');
            self::assertSame(4096, $byId['vm:linux-vm']['sizeBytes']);
            self::assertTrue($byId['vm:linux-vm']['running']);
            self::assertFalse($byId['vm:linux-vm']['recommended']);
            self::assertArrayNotHasKey('vm:diskless', $byId);
            self::assertArrayNotHasKey('vm:bad,name', $byId);
        } finally {
            $env->cleanup();
        }
    }
}
