<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use InvalidArgumentException;
use Lifeboat\Api;
use Lifeboat\BackupJob;
use Lifeboat\Files;
use Lifeboat\JobState;
use Lifeboat\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * The web API, with the background worker replaced by a recorder.
 */
final class ApiTest extends TestCase
{
    private TestEnv $env;
    private Api $api;
    /** @var list<list<string>> */
    private array $launched = [];

    protected function setUp(): void
    {
        if (TestEnv::restic() === '') {
            self::markTestSkipped('restic is not installed.');
        }
        $this->env = new TestEnv();
        $this->api = new Api($this->env->app, function (array $args): void {
            $this->launched[] = $args;
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->env)) {
            $this->env->cleanup();
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function settings(string $password = 'correct horse battery'): array
    {
        return [
            'setupComplete' => true,
            'password' => $password,
            'destinations' => [['id' => 'local', 'name' => 'Local', 'provider' => 'local', 'settings' => ['path' => $this->env->root . '/repo']]],
            'items' => ['flash' => ['enabled' => true]],
        ];
    }

    private function backup(): void
    {
        $id = JobState::newId('backup');
        $job = new BackupJob($this->env->paths, $this->env->app->destinations, $this->env->containers, new JobState($this->env->paths, 'backup', $id), static fn (): bool => false);
        self::assertSame('success', $job->run($this->env->app->config->load(), $id, 'manual')['status']);
    }

    public function testBootstrapNeverContainsSecrets(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $json = json_encode($this->api->handle('bootstrap', []), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('correct horse battery', $json);
        self::assertTrue($this->api->handle('bootstrap', [])['config']['hasPassword']);
    }

    public function testThePasswordCannotBeChangedOnceSet(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $this->api->handle('saveConfig', ['config' => $this->settings('')]);
        self::assertSame('correct horse battery', $this->env->app->config->load()['password'], 'a blank password keeps the stored one');
        $this->expectException(InvalidArgumentException::class);
        $this->api->handle('saveConfig', ['config' => $this->settings('another password entirely')]);
    }

    public function testSetupRefusesAPasswordThatCannotOpenExistingBackups(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $this->backup();
        unlink($this->env->paths->configFile());

        try {
            $this->api->handle('saveConfig', ['config' => $this->settings('not the right password')]);
            self::fail('a wrong password was accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('different password', $e->getMessage());
        }
        self::assertFalse($this->env->app->config->exists(), 'nothing is saved, so the user is not locked out');
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        self::assertTrue($this->env->app->config->load()['setupComplete']);
    }

    public function testConnectionTestReportsExistingBackupsAndWrongPasswords(): void
    {
        $dest = $this->settings()['destinations'][0];
        self::assertFalse($this->api->handle('testDestination', ['destination' => $dest])['hasBackups']);
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $this->backup();
        unlink($this->env->paths->configFile());

        self::assertTrue($this->api->handle('testDestination', ['destination' => $dest])['hasBackups'], 'found without knowing the password');
        self::assertStringContainsString('Found 1 backup', $this->api->handle('testDestination', ['destination' => $dest, 'password' => 'correct horse battery'])['message']);
        $this->expectExceptionMessage('password is wrong');
        $this->api->handle('testDestination', ['destination' => $dest, 'password' => 'not the right password']);
    }

    public function testASetUpServerCannotBeMadeToAdoptSettingsFromABackup(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $this->backup();
        $snapshot = $this->api->handle('runs', ['destinationId' => 'local'])['runs'][0]['snapshot'];

        $this->api->handle('restore', ['destinationId' => 'local', 'snapshot' => $snapshot, 'items' => ['flash'], 'adoptConfig' => true]);
        self::assertSame('restore', $this->launched[0][0]);
        $request = Files::readJson($this->launched[0][2]);
        self::assertFalse($request['adoptConfig']);
        self::assertSame(0600, fileperms($this->launched[0][2]) & 0777, 'the request holds secrets');

        $this->expectExceptionMessage('Choose at least one item');
        $this->api->handle('restore', ['destinationId' => 'local', 'snapshot' => $snapshot, 'items' => [], 'adoptConfig' => true]);
    }

    public function testAFreshServerMayAdoptSettings(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $this->backup();
        $dest = $this->settings()['destinations'][0];
        unlink($this->env->paths->configFile());
        $runs = $this->api->handle('runs', ['destination' => $dest, 'password' => 'correct horse battery'])['runs'];
        $detail = $this->api->handle('run', ['destination' => $dest, 'password' => 'correct horse battery', 'snapshot' => $runs[0]['snapshot']]);
        self::assertSame(['flash'], array_column($detail['items'], 'id'));

        $this->api->handle('restore', ['destination' => $dest, 'password' => 'correct horse battery', 'snapshot' => $runs[0]['snapshot'], 'items' => ['flash'], 'adoptConfig' => true]);
        self::assertTrue(Files::readJson($this->launched[0][2])['adoptConfig']);
    }

    public function testRejectsMalformedRequests(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        foreach ([
            ['restore', ['destinationId' => 'local', 'snapshot' => '../../etc', 'items' => ['flash']]],
            ['restore', ['destinationId' => 'nope', 'snapshot' => 'abcdef12', 'items' => ['flash']]],
            ['run', ['destinationId' => 'local', 'snapshot' => '--help']],
            ['nonsense', []],
        ] as [$action, $payload]) {
            try {
                $this->api->handle($action, $payload);
                self::fail("$action accepted a malformed request");
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->launched);
            }
        }
    }

    public function testDamagedSettingsAreNeverMistakenForAFreshInstall(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        file_put_contents($this->env->paths->configFile(), '{"setupComplete": tru');
        self::assertTrue($this->api->handle('bootstrap', [])['configUnreadable']);
        $this->expectExceptionMessage('cannot be read');
        $this->api->handle('saveConfig', ['config' => $this->settings('a brand new password')]);
    }

    public function testStartingAJobShowsProgressImmediately(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $this->api->handle('runBackup', []);
        self::assertSame([['backup', '--trigger', 'manual']], $this->launched);
        self::assertSame('running', $this->api->handle('job', [])['job']['status']);
    }

    public function testStatsAreMeasuredAndPriced(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $this->backup();
        $stats = $this->api->handle('stats', ['destinationId' => 'local']);
        self::assertGreaterThan(0, $stats['bytes']);
        self::assertNull($stats['monthlyUsd'], 'a local folder has no price');
    }

    public function testRecoveryKitHoldsWhatARestoreNeeds(): void
    {
        $this->api->handle('saveConfig', ['config' => $this->settings()]);
        $kit = $this->api->handle('recoveryKit', []);
        self::assertSame('correct horse battery', $kit['password']);
        self::assertSame($this->env->root . '/repo', $kit['destinations'][0]['fields'][0]['value']);
    }
}
