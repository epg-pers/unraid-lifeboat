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
        $built = Manifest::build('backup-1', '1.0.0', [['id' => 'flash', 'type' => 'flash', 'name' => 'Unraid settings', 'paths' => ['/boot/config'], 'snapshot' => 'abc']], [], ['plex']);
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
}
