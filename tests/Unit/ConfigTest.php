<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use InvalidArgumentException;
use Lifeboat\Config;
use Lifeboat\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private TestEnv $env;
    private Config $config;

    protected function setUp(): void
    {
        $this->env = new TestEnv();
        $this->config = $this->env->app->config;
    }

    protected function tearDown(): void
    {
        $this->env->cleanup();
    }

    /**
     * @return array<string,mixed>
     */
    private function valid(): array
    {
        return [
            'setupComplete' => true,
            'password' => 'a long enough password',
            'destinations' => [['id' => 'main', 'name' => '', 'provider' => 'r2',
                'settings' => ['account_id' => 'a', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 'shh']]],
            'items' => ['flash' => ['enabled' => true], 'container:plex' => ['enabled' => true, 'mode' => 'stop', 'paths' => ['/mnt/user/appdata/plex/']]],
        ];
    }

    public function testLoadReturnsDefaultsWhenNothingIsSaved(): void
    {
        $loaded = $this->config->load();
        self::assertFalse($loaded['setupComplete']);
        self::assertSame('03:00', $loaded['schedule']['time']);
        self::assertFalse($this->config->exists());
    }

    public function testSaveAndLoadRoundTrip(): void
    {
        $saved = $this->config->save($this->valid());
        self::assertSame($saved, $this->config->load());
        self::assertSame('Cloudflare R2', $saved['destinations'][0]['name']);
        self::assertSame(['/mnt/user/appdata/plex'], $saved['items']['container:plex']['paths']);
        self::assertSame(0600, fileperms($this->env->paths->configFile()) & 0777);
    }

    public function testRejectsShortPassword(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->config->validate(['password' => 'short'] + $this->valid());
    }

    public function testSetupNeedsADestination(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->config->validate(['destinations' => []] + $this->valid());
    }

    public function testRejectsDuplicateDestinationIds(): void
    {
        $config = $this->valid();
        $config['destinations'][] = $config['destinations'][0];
        $this->expectException(InvalidArgumentException::class);
        $this->config->validate($config);
    }

    public function testRejectsUnknownItem(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->config->validate(['items' => ['container:bad name; rm -rf' => ['enabled' => true]]] + $this->valid());
    }

    public function testRejectsRelativeAndTraversingPaths(): void
    {
        foreach (['relative/path', '/mnt/user/../../etc', ''] as $bad) {
            try {
                Config::cleanPath($bad);
                self::fail("Accepted $bad");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsBadTime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->config->validate(['schedule' => ['time' => '25:00']] + $this->valid());
    }

    public function testClampsNumbersIntoRange(): void
    {
        $clean = $this->config->validate(['retention' => ['daily' => 0, 'weekly' => -5, 'monthly' => 9999], 'limits' => ['stopTimeout' => 1]] + $this->valid());
        self::assertSame(['daily' => 1, 'weekly' => 0, 'monthly' => 240], $clean['retention']);
        self::assertSame(5, $clean['limits']['stopTimeout']);
    }

    public function testRedactRemovesEverySecret(): void
    {
        $redacted = $this->config->redact($this->config->save($this->valid()));
        self::assertSame('', $redacted['password']);
        self::assertTrue($redacted['hasPassword']);
        self::assertSame('', $redacted['destinations'][0]['settings']['secret_access_key']);
        self::assertTrue($redacted['destinations'][0]['secretsSet']['secret_access_key']);
        self::assertStringNotContainsString('shh', (string) json_encode($redacted));
        self::assertStringNotContainsString('a long enough password', (string) json_encode($redacted));
    }

    public function testMergeSecretsKeepsStoredValuesWhenBlank(): void
    {
        $stored = $this->config->save($this->valid());
        $incoming = $this->config->redact($stored);
        $incoming['destinations'][0]['settings']['bucket'] = 'renamed';
        $merged = $this->config->validate($this->config->mergeSecrets($incoming, $stored));
        self::assertSame('shh', $merged['destinations'][0]['settings']['secret_access_key']);
        self::assertSame('renamed', $merged['destinations'][0]['settings']['bucket']);
        self::assertSame('a long enough password', $merged['password']);
    }

    public function testMergeSecretsDoesNotLeakAcrossProviders(): void
    {
        $stored = $this->config->save($this->valid());
        $incoming = $this->config->redact($stored);
        $incoming['destinations'][0]['provider'] = 'b2';
        $merged = $this->config->mergeSecrets($incoming, $stored);
        self::assertSame('', $merged['destinations'][0]['settings']['secret_access_key']);
    }
}
