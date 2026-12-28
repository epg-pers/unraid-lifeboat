<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use InvalidArgumentException;
use Lifeboat\Providers;
use PHPUnit\Framework\TestCase;

final class ProvidersTest extends TestCase
{
    private Providers $providers;

    protected function setUp(): void
    {
        $this->providers = new Providers(dirname(__DIR__, 2) . '/plugin/src/usr/local/emhttp/plugins/lifeboat/providers');
    }

    public function testShipsTheLaunchProviders(): void
    {
        $ids = array_column($this->providers->all(), 'id');
        foreach (['r2', 'b2', 'aws', 's3', 'local'] as $expected) {
            self::assertContains($expected, $ids);
        }
    }

    public function testBuildsAnR2Repository(): void
    {
        $repo = $this->providers->repository('r2', [
            'account_id' => 'abc123', 'bucket' => 'my-bucket', 'access_key_id' => 'AK', 'secret_access_key' => 'SK', 'prefix' => '/tower/',
        ]);
        self::assertSame('s3:https://abc123.r2.cloudflarestorage.com/my-bucket/tower', $repo['repository']);
        self::assertSame(['AWS_ACCESS_KEY_ID' => 'AK', 'AWS_SECRET_ACCESS_KEY' => 'SK'], $repo['env']);
    }

    public function testAppliesTheDefaultFolder(): void
    {
        $repo = $this->providers->repository('r2', ['account_id' => 'a', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's']);
        self::assertStringEndsWith('/b/lifeboat', $repo['repository']);
    }

    public function testPassesTheRegionForAmazon(): void
    {
        $repo = $this->providers->repository('aws', ['region' => 'eu-west-2', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's']);
        self::assertSame('s3:https://s3.eu-west-2.amazonaws.com/b/lifeboat', $repo['repository']);
        self::assertSame(['s3.region=eu-west-2'], $repo['options']);
    }

    public function testLocalFolderIsUsedAsIs(): void
    {
        self::assertSame('/mnt/disks/usb/lifeboat', $this->providers->repository('local', ['path' => '/mnt/disks/usb/lifeboat'])['repository']);
    }

    public function testRejectsMissingRequiredField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Bucket name is required.');
        $this->providers->validate('r2', ['account_id' => 'a', 'access_key_id' => 'k', 'secret_access_key' => 's']);
    }

    public function testRejectsPathTraversalInFolder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->providers->validate('r2', ['account_id' => 'a', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's', 'prefix' => 'a/../b']);
    }

    public function testRejectsEndpointWithoutScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->providers->validate('s3', ['endpoint' => 's3.example.com', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's']);
    }

    public function testRejectsRelativeLocalFolder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->providers->validate('local', ['path' => 'backups']);
    }

    public function testUnknownProvider(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->providers->get('nope');
    }

    public function testKnowsWhichFieldsAreSecret(): void
    {
        self::assertSame(['secret_access_key'], $this->providers->secretFields('r2'));
        self::assertSame([], $this->providers->secretFields('local'));
    }

    public function testRejectsValuesThatWouldChangeTheHostConnectedTo(): void
    {
        foreach ([['account_id' => 'evil.example/x'], ['bucket' => 'b/../other'], ['account_id' => 'a b']] as $bad) {
            try {
                $this->providers->validate('r2', $bad + ['account_id' => 'a', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's']);
                self::fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('may only contain', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $this->providers->validate('s3', ['endpoint' => 'https://ok.example@evil.example', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's']);
    }

    public function testEveryQuotedPriceSaysWhereAndWhenItWasChecked(): void
    {
        foreach ($this->providers->all() as $def) {
            if (!isset($def['pricing'])) {
                continue;
            }
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) ($def['pricing']['checked'] ?? ''), $def['id']);
            self::assertStringStartsWith('https://', (string) ($def['pricing']['source'] ?? ''), $def['id']);
            self::assertGreaterThan(0, $def['pricing']['storagePerGbMonthUsd']);
        }
    }
}
