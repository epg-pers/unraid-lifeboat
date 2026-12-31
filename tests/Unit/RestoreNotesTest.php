<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use Lifeboat\Providers;
use Lifeboat\RestoreNotes;
use Lifeboat\System\ProcResult;
use Lifeboat\System\Runner;
use Lifeboat\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The instructions for opening the backups without Lifeboat.
 */
final class RestoreNotesTest extends TestCase
{
    private TestEnv $env;
    /** @var list<array{argv:list<string>,stdin:?string,file:string}> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->env = new TestEnv();
    }

    protected function tearDown(): void
    {
        $this->env->cleanup();
    }

    /**
     * @param string $onlyRegion the storage refuses every other region
     */
    private function notes(int $code = 0, string $onlyRegion = ''): RestoreNotes
    {
        $runner = new class ($code, $onlyRegion, $this->ran) implements Runner {
            /**
             * @param list<array{argv:list<string>,stdin:?string,file:string}> $ran
             */
            public function __construct(private readonly int $code, private readonly string $onlyRegion, private array &$ran)
            {
            }

            public function run(array $argv, array $env = [], ?string $stdin = null, ?callable $onLine = null, int $timeout = 0, ?string $cwd = null, ?callable $onChunk = null): ProcResult
            {
                $upload = array_search('--upload-file', $argv, true);
                $this->ran[] = ['argv' => $argv, 'stdin' => $stdin, 'file' => $upload === false ? '' : (string) file_get_contents($argv[$upload + 1])];
                if ($upload === false) {
                    return new ProcResult(0, '<?xml version="1.0"?><LocationConstraint xmlns="http://s3.amazonaws.com/doc/2006-03-01/">' . $this->onlyRegion . '</LocationConstraint>', '');
                }
                $code = $this->onlyRegion === '' || in_array("aws:amz:{$this->onlyRegion}:s3", $argv, true) ? $this->code : 22;
                return new ProcResult($code, '', $code === 0 ? '' : 'curl: (22) The requested URL returned error: 403');
            }
        };
        return new RestoreNotes($this->env->paths, new Providers($this->env->paths->providersDir()), $runner);
    }

    /**
     * @return array<string,array{string,array<string,string>,string,string,string}>
     */
    public static function onlineStorage(): array
    {
        $keys = ['bucket' => 'my-bucket', 'access_key_id' => 'KEYID', 'secret_access_key' => 'se"cr\\et'];
        return [
            'r2' => ['r2', $keys + ['account_id' => 'acc'], 's3:https://acc.r2.cloudflarestorage.com/my-bucket/lifeboat', 'https://acc.r2.cloudflarestorage.com/my-bucket/lifeboat/HOW-TO-RESTORE.txt', 'us-east-1'],
            'b2' => ['b2', $keys + ['region' => 'eu-central-003'], 's3:https://s3.eu-central-003.backblazeb2.com/my-bucket/lifeboat', 'https://s3.eu-central-003.backblazeb2.com/my-bucket/lifeboat/HOW-TO-RESTORE.txt', 'eu-central-003'],
            'aws' => ['aws', $keys + ['region' => 'eu-west-2', 'prefix' => 'a/b'], 's3:https://s3.eu-west-2.amazonaws.com/my-bucket/a/b', 'https://s3.eu-west-2.amazonaws.com/my-bucket/a/b/HOW-TO-RESTORE.txt', 'eu-west-2'],
            'other' => ['s3', $keys + ['endpoint' => 'http://minio:9000/'], 's3:http://minio:9000/my-bucket/lifeboat', 'http://minio:9000/my-bucket/lifeboat/HOW-TO-RESTORE.txt', 'us-east-1'],
        ];
    }

    /**
     * @param array<string,string> $settings
     */
    #[DataProvider('onlineStorage')]
    public function testNamesTheStorageAndNeverTheKeys(string $provider, array $settings, string $repository, string $url, string $region): void
    {
        $this->notes()->save(['id' => 'x', 'name' => 'X', 'provider' => $provider, 'settings' => $settings]);
        $sent = $this->ran[0];
        self::assertStringContainsString("\$env:RESTIC_REPOSITORY='$repository'", $sent['file']);
        self::assertStringContainsString("export RESTIC_REPOSITORY='$repository'", $sent['file']);
        self::assertStringContainsString('An access key for this storage', $sent['file']);
        self::assertStringNotContainsString('KEYID', $sent['file']);
        self::assertStringNotContainsString('se"cr', $sent['file']);
        self::assertSame($provider === 'aws', str_contains($sent['file'], 'AWS_DEFAULT_REGION'));

        $command = implode(' ', $sent['argv']);
        self::assertStringEndsWith('--url ' . $url, $command);
        self::assertStringContainsString("aws:amz:$region:s3", $command);
        self::assertStringNotContainsString('se"cr', $command, 'the key never appears among the arguments');
        self::assertSame("user = \"KEYID:se\\\"cr\\\\et\"\n", $sent['stdin']);
        self::assertSame([], glob($this->env->paths->scratchDir . '/*'), 'nothing is left behind');
    }

    public function testAFolderNeedsNoKey(): void
    {
        $folder = $this->env->root . '/usb';
        $this->notes()->save(['id' => 'x', 'name' => 'X', 'provider' => 'local', 'settings' => ['path' => $folder]]);
        $text = (string) file_get_contents($folder . '/HOW-TO-RESTORE.txt');
        self::assertStringContainsString('Use the folder this file is in', $text);
        self::assertStringNotContainsString('access key', $text);
        self::assertStringNotContainsString('AWS', $text);
        self::assertStringNotContainsString($folder, $text, 'the path on this server means nothing on another computer');
        self::assertSame([], $this->ran);
    }

    public function testNamesNoProvider(): void
    {
        $text = $this->notes()->text(['provider' => 's3', 'settings' => ['endpoint' => 'https://store.example', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's']]);
        self::assertDoesNotMatchRegularExpression('/cloudflare|backblaze|amazon|\br2\b/i', $text);
        self::assertStringContainsString('type .\\restic.exe instead', $text);
        self::assertLessThanOrEqual(80, max(array_map('strlen', explode("\n", $text))), 'fits a plain text window');
    }

    public function testStorageThatWantsAnotherRegionIsAskedWhichOne(): void
    {
        $settings = ['endpoint' => 'https://store.example', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's'];
        $this->notes(0, 'eu-central-1')->save(['provider' => 's3', 'settings' => $settings]);
        self::assertCount(3, $this->ran);
        self::assertStringEndsWith('--url https://store.example/b?location=', implode(' ', $this->ran[1]['argv']));
        self::assertContains('aws:amz:eu-central-1:s3', $this->ran[2]['argv']);
        self::assertStringContainsString('LIFEBOAT BACKUPS', $this->ran[2]['file']);
    }

    public function testARefusedUploadIsReported(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('403');
        $this->notes(22)->save(['provider' => 'r2', 'settings' => ['account_id' => 'a', 'bucket' => 'b', 'access_key_id' => 'k', 'secret_access_key' => 's']]);
    }
}
