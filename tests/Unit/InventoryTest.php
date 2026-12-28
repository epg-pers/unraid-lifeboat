<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use Lifeboat\Inventory;
use Lifeboat\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

final class InventoryTest extends TestCase
{
    public function testSeparatesAppdataFromOtherMounts(): void
    {
        $split = Inventory::splitMounts([
            ['source' => '/mnt/user/appdata/plex', 'destination' => '/config'],
            ['source' => '/mnt/cache/appdata/plex/transcode/', 'destination' => '/transcode'],
            ['source' => '/mnt/user/media', 'destination' => '/media'],
            ['source' => '/var/run/docker.sock', 'destination' => '/var/run/docker.sock'],
            ['source' => '/mnt/user/appdata', 'destination' => '/all'],
            ['source' => '/mnt/user', 'destination' => '/everything'],
        ]);
        self::assertSame(['/mnt/cache/appdata/plex/transcode', '/mnt/user/appdata/plex'], $split['data']);
        self::assertSame(['/mnt/user/appdata', '/mnt/user/media'], $split['other']);
    }

    public function testDropsFoldersInsideOtherFolders(): void
    {
        self::assertSame(['/a/b', '/a/bc'], Inventory::dropNested(['/a/b/c', '/a/b', '/a/bc', '/a/b']));
    }

    public function testListsFlashVmsAndContainers(): void
    {
        $env = new TestEnv();
        try {
            $env->containers->add('plex', ['/mnt/user/appdata/plex', '/mnt/user/media']);
            $env->containers->add('helper', []);
            $result = $env->app->inventory->items();
            $byId = array_column($result['items'], null, 'id');
            self::assertSame('', $result['dockerError']);
            self::assertTrue($byId['flash']['available']);
            self::assertTrue($byId['vms']['available']);
            self::assertTrue($byId['container:plex']['recommended']);
            self::assertSame(['/mnt/user/appdata/plex'], $byId['container:plex']['dataPaths']);
            self::assertFalse($byId['container:helper']['recommended']);
        } finally {
            $env->cleanup();
        }
    }
}
