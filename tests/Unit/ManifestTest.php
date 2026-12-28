<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use InvalidArgumentException;
use Lifeboat\Manifest;
use PHPUnit\Framework\TestCase;

final class ManifestTest extends TestCase
{
    public function testBuildAndParseRoundTrip(): void
    {
        $built = Manifest::build('backup-1', '1.0.0', [['id' => 'flash', 'type' => 'flash', 'name' => 'Unraid settings', 'paths' => ['/boot/config'], 'snapshot' => 'abcdef01']], [], ['plex']);
        $parsed = Manifest::parse((string) json_encode($built));
        self::assertSame('backup-1', $parsed['runId']);
        self::assertSame(['plex'], $parsed['autostart']);
        self::assertSame('flash', $parsed['items'][0]['id']);
    }

    public function testRejectsGarbage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Manifest::parse('not json');
    }

    public function testRejectsNewerFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('newer version');
        Manifest::parse((string) json_encode(['version' => Manifest::VERSION + 1, 'items' => []]));
    }

    public function testIgnoresItemsThatCouldReachOutsideTheirPlace(): void
    {
        $good = ['id' => 'container:ok', 'type' => 'container', 'name' => 'ok', 'paths' => ['/mnt/user/appdata/ok'], 'snapshot' => 'abcdef0123'];
        $manifest = Manifest::parse((string) json_encode(['version' => 1, 'items' => [
            $good,
            ['type' => 'container', 'name' => '../../etc/cron.d/x', 'paths' => [], 'snapshot' => 'abcdef0123'],
            ['type' => 'container', 'name' => 'flag', 'paths' => [], 'snapshot' => '--target=/'],
            ['type' => 'mystery', 'name' => 'x', 'paths' => [], 'snapshot' => 'abcdef0123'],
        ], 'networks' => [['name' => 'proxynet'], ['name' => '--driver=evil']]]));
        self::assertSame(['container:ok'], array_column($manifest['items'], 'id'));
        self::assertSame(['proxynet'], array_column($manifest['networks'], 'name'));
    }

    public function testRejectsPathsThatClimbOutOfTheirFolder(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Manifest::parse((string) json_encode(['version' => 1, 'items' => [
            ['type' => 'container', 'name' => 'x', 'paths' => ['/mnt/user/appdata/../../../etc'], 'snapshot' => 'abcdef0123'],
        ]]));
    }
}
