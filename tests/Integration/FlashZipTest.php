<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use InvalidArgumentException;
use Lifeboat\Api;
use Lifeboat\BackupJob;
use Lifeboat\Files;
use Lifeboat\FlashZip;
use Lifeboat\JobState;
use Lifeboat\RestoreNotes;
use Lifeboat\Tests\Support\TestEnv;
use Lifeboat\Worker;
use PHPUnit\Framework\TestCase;

/**
 * The whole flash drive as one ZIP, from backup to download, and the instructions kept beside the backups.
 */
final class FlashZipTest extends TestCase
{
    private TestEnv $env;

    protected function setUp(): void
    {
        if (TestEnv::restic() === '') {
            self::markTestSkipped('restic is not installed.');
        }
        $this->env = new TestEnv();
        $this->env->flashDrive();
    }

    protected function tearDown(): void
    {
        if (isset($this->env)) {
            $this->env->cleanup();
        }
    }

    /**
     * @param array<string,array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private function backup(array $items = ['flash' => ['enabled' => true], 'flash-zip' => ['enabled' => true]]): array
    {
        $config = $this->env->config($items);
        $id = JobState::newId('backup');
        $job = new BackupJob($this->env->paths, $this->env->app->destinations, $this->env->containers, new JobState($this->env->paths, 'backup', $id), fn (): bool => $this->env->app->cancelled(), notes: $this->env->app->notes);
        return $job->run($config, $id, 'manual');
    }

    /**
     * @param array<string,mixed> $run
     * @return array{filename:string,bytes:int,content:string}
     */
    private function download(array $run): array
    {
        $zip = (new Api($this->env->app))->flashZip(['destinationId' => 'local', 'snapshot' => $run['destinations']['local']['manifest']]);
        $content = '';
        $zip['send'](static function (string $chunk) use (&$content): void {
            $content .= $chunk;
        });
        return ['filename' => $zip['filename'], 'bytes' => $zip['bytes'], 'content' => $content];
    }

    /**
     * @return list<string> the files in an archive made by the stand-in zip program
     */
    private function names(string $archive): array
    {
        $file = $this->env->root . '/downloaded';
        file_put_contents($file, $archive);
        exec('tar -tf ' . escapeshellarg($file), $names, $code);
        self::assertSame(0, $code, 'the archive is complete');
        $names = array_values(array_filter($names, static fn (string $n): bool => !str_ends_with($n, '/')));
        sort($names);
        return $names;
    }

    public function testTheWholeDriveComesBackAsItWasLessWhatUnraidLeavesOut(): void
    {
        file_put_contents($this->env->paths->flashRoot() . '/binary', $binary = "\n\n" . random_bytes(300_000) . "\n");
        $run = $this->backup();
        self::assertSame('success', $run['status'], $run['message']);

        $download = $this->download($run);
        self::assertSame($download['bytes'], strlen($download['content']), 'the size promised to the browser is the size sent');
        self::assertStringContainsString($binary, $download['content'], 'data that is not text arrives unchanged');
        $names = $this->names($download['content']);
        self::assertContains('bzimage', $names, 'names start at the top of the stick');
        self::assertContains('syslinux/syslinux.cfg', $names);
        self::assertContains('config/plugins/lifeboat/config.json', $names);
        self::assertSame([], preg_grep('#^(prev|previous|\.git)/#', $names));
        self::assertMatchesRegularExpression('/^[a-z0-9._]+-v[A-Za-z0-9._]+-flash-backup-\d{8}-\d{4}\.zip$/', $download['filename']);
    }

    public function testOneSpoiltAttemptIsTriedAgain(): void
    {
        $zip = $this->env->paths->zipBin;
        $marker = $this->env->root . '/failed-once';
        rename($zip, $zip . '.real');
        file_put_contents($zip, "#!/bin/sh\nif [ ! -e '$marker' ]; then touch '$marker'; echo half; exit 18; fi\nexec '$zip.real' \"$@\"\n");
        chmod($zip, 0755);
        $run = $this->backup();
        self::assertFileExists($marker);
        self::assertSame('success', $run['status'], $run['message']);
        self::assertContains('bzimage', $this->names($this->download($run)['content']));
    }

    public function testAZipThatCannotBeMadeFailsOnItsOwnAndIsNeverStoredInHalf(): void
    {
        file_put_contents($this->env->paths->zipBin, "#!/bin/sh\necho x >> '{$this->env->root}/tries'\necho half\necho 'zip warning: could not open for reading: config/broken.cfg' >&2\nexit 18\n");
        $run = $this->backup();
        self::assertSame('warning', $run['status']);
        self::assertSame(['flash' => 'success', 'flash-zip' => 'failed'], array_column($run['items'], 'status', 'id'));
        self::assertStringContainsString('config/broken.cfg', $run['items'][1]['message'], 'the file at fault is named');
        self::assertStringContainsString('USB stick may be failing', $run['items'][1]['message']);
        self::assertCount(2, (array) file($this->env->root . '/tries'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not hold a copy of the whole flash drive');
        $this->download($run);
    }

    public function testCancellingDoesNotStartASecondAttempt(): void
    {
        $cancel = $this->env->paths->cancelFile();
        Files::ensureDir(dirname($cancel));
        file_put_contents($this->env->paths->zipBin, "#!/bin/sh\necho x >> '{$this->env->root}/tries'\ntouch '$cancel'\nsleep 3\nexit 18\n");
        $run = $this->backup(['flash-zip' => ['enabled' => true]]);
        self::assertSame('cancelled', $run['status']);
        self::assertCount(1, (array) file($this->env->root . '/tries'));
        self::assertStringNotContainsString('Trying once more', implode("\n", JobState::read($this->env->paths)['log'] ?? []));
    }

    public function testOneUnreachableDestinationDoesNotLoseTheZipAtTheOther(): void
    {
        $blocked = $this->env->root . '/second';
        $config = $this->env->config(['flash-zip' => ['enabled' => true]]);
        $config['destinations'][] = ['id' => 'second', 'name' => 'Second', 'provider' => 'local', 'enabled' => true, 'settings' => ['path' => $blocked]];
        $id = JobState::newId('backup');
        $this->env->runner->onRun = static function (array $argv) use ($blocked): void {
            // The storage disappears just before the ZIP is sent to it.
            if (in_array($blocked, $argv, true) && in_array('--stdin-from-command', $argv, true)) {
                Files::removeTree($blocked);
            }
        };
        $job = new BackupJob($this->env->paths, $this->env->app->destinations, $this->env->containers, new JobState($this->env->paths, 'backup', $id), static fn (): bool => false, notes: $this->env->app->notes);
        $run = $job->run($config, $id, 'manual');
        self::assertSame('warning', $run['items'][0]['status']);
        self::assertSame(['local'], array_keys($run['items'][0]['snapshots']));
        self::assertContains('bzimage', $this->names($this->download($run)['content']));
    }

    /** Through the worker, as a real backup runs: this is where the instructions are switched on. */
    public function testABackupStartedByTheWorkerLeavesTheInstructions(): void
    {
        $this->env->config(['flash-zip' => ['enabled' => true]]);
        self::assertSame(Worker::EXIT_OK, (new Worker($this->env->app))->main(['backup', '--trigger', 'manual']));
        self::assertFileExists($this->env->root . '/repo/' . RestoreNotes::FILENAME);
    }

    public function testAFlashDriveThatCannotBeReadIsReported(): void
    {
        unlink($this->env->paths->flashRoot() . '/bzimage');
        self::assertFalse(FlashZip::available($this->env->paths));
        $item = $this->backup()['items'][1];
        self::assertSame('failed', $item['status']);
        self::assertStringContainsString('flash drive could not be read', $item['message']);
    }

    public function testABackupWithoutTheZipCannotBeDownloaded(): void
    {
        $run = $this->backup(['flash' => ['enabled' => true]]);
        $this->expectException(InvalidArgumentException::class);
        $this->download($run);
    }

    public function testInstructionsAreLeftBesideTheBackupsAndDoNotUpsetThem(): void
    {
        $run = $this->backup();
        $file = $this->env->root . '/repo/' . RestoreNotes::FILENAME;
        self::assertFileExists($file);
        $text = (string) file_get_contents($file);
        self::assertStringContainsString('item=flash-zip', $text);
        self::assertStringNotContainsString('correct horse battery', $text);
        self::assertSame([], $this->env->app->maintenance->check($this->env->app->config->load()));
        self::assertSame('success', $run['status']);
    }

    /** The commands in the instructions, run as they are written, bring the ZIP back without any of Lifeboat's code. */
    public function testTheInstructionsWork(): void
    {
        $this->backup();
        $text = (string) file_get_contents($this->env->root . '/repo/' . RestoreNotes::FILENAME);
        self::assertSame(1, preg_match('#^\s+\./(restic .*flash-zip.*)$#m', $text, $m));
        $work = $this->env->root . '/elsewhere';
        Files::ensureDir($work);
        symlink(TestEnv::restic(), $work . '/restic');
        $env = 'RESTIC_REPOSITORY=' . escapeshellarg($this->env->root . '/repo') . ' RESTIC_CACHE_DIR=' . escapeshellarg($work . '/cache');
        exec('cd ' . escapeshellarg($work) . " && echo 'correct horse battery' | $env ./{$m[1]} 2>&1", $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        self::assertContains('bzimage', $this->names((string) file_get_contents($work . '/flash/' . FlashZip::FILENAME)));
    }

    public function testTheBackupIsGoodEvenWhenTheInstructionsCannotBeSaved(): void
    {
        $this->backup();
        unlink($this->env->root . '/repo/' . RestoreNotes::FILENAME);
        mkdir($this->env->root . '/repo/' . RestoreNotes::FILENAME); // a folder is in the way
        self::assertSame('success', $this->backup()['status']);
    }

    /** With the real program, where it is installed: the result is a sound ZIP that other tools can read. */
    public function testTheRealZipProgramMakesASoundZip(): void
    {
        if (!is_executable('/usr/bin/zip') || !is_executable('/usr/bin/unzip')) {
            self::markTestSkipped('zip is not installed.'); // continuous integration has it, and does not allow skipping
        }
        unlink($this->env->paths->zipBin);
        symlink('/usr/bin/zip', $this->env->paths->zipBin);
        $file = $this->env->root . '/real.zip';
        file_put_contents($file, $this->download($this->backup())['content']);
        exec('unzip -tq ' . escapeshellarg($file) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        exec('unzip -Z1 ' . escapeshellarg($file), $names);
        self::assertContains('syslinux/syslinux.cfg', $names);
        self::assertSame([], preg_grep('#^(prev|previous|\.git)/#', $names));
    }
}
