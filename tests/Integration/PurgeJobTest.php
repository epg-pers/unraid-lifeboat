<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Integration;

use Lifeboat\Api;
use Lifeboat\Restic;
use Lifeboat\Tests\Support\TestEnv;
use Lifeboat\Worker;
use PHPUnit\Framework\TestCase;

final class PurgeJobTest extends TestCase
{
    private TestEnv $env;
    private string $dir;
    private string $media;
    /** @var list<list<string>> */
    private array $launched = [];

    protected function setUp(): void
    {
        if (TestEnv::restic() === '') {
            self::markTestSkipped('restic is not installed.');
        }
        $this->env = new TestEnv();
        $this->dir = $this->env->container('cam', ['config/settings.json' => '{"a":1}', 'media/clip[1].bin' => random_bytes(200000), 'media-kept/x' => 'similar name']);
        $this->env->container('other', ['data' => 'untouched']);
        $this->media = $this->dir . '/media';
    }

    protected function tearDown(): void
    {
        if (isset($this->env)) {
            $this->env->cleanup();
        }
    }

    /**
     * @param list<string> $camFolders
     */
    private function configure(array $camFolders): void
    {
        $this->env->config([
            'container:cam' => ['enabled' => true, 'mode' => 'stop', 'paths' => array_map(fn (string $f): string => $this->dir . '/' . $f, $camFolders)],
            'container:other' => ['enabled' => true, 'mode' => 'stop', 'paths' => [dirname($this->dir) . '/other']],
        ]);
    }

    /**
     * @phpstan-impure each backup is a new run with its own result
     */
    private function backUp(Worker $worker): int
    {
        return $worker->main(['backup', '--trigger', 'manual']);
    }

    private function restic(): Restic
    {
        $config = $this->env->app->config->load();
        return $this->env->app->destinations->restic($config['destinations'][0], (string) $config['password']);
    }

    /**
     * @return list<array<string,string>> what a restore of each stored copy of the container would write
     */
    private function storedCopies(): array
    {
        $copies = [];
        foreach ($this->restic()->snapshots([Restic::TAG, Restic::itemTag('container:cam')]) as $n => $snap) {
            $target = $this->env->root . '/look-' . $n . '-' . substr($snap['id'], 0, 6);
            $this->restic()->restore($snap['id'], $target);
            $copies[] = TestEnv::snapshot($target . $this->dir);
        }
        return $copies;
    }

    public function testAFolderIsTakenOutOfEveryBackupAndTheBackupsStillRestore(): void
    {
        $worker = new Worker($this->env->app);
        $this->configure(['config', 'media', 'media-kept']);
        self::assertSame(Worker::EXIT_OK, $this->backUp($worker));
        file_put_contents($this->dir . '/config/settings.json', '{"a":2}');
        sleep(1); // run ids are per second
        self::assertSame(Worker::EXIT_OK, $this->backUp($worker));
        $before = $this->restic()->stats()['bytes'];
        self::assertArrayHasKey('media/clip[1].bin', $this->storedCopies()[0]);

        $recorded = $this->env->app->history->all();
        self::assertGreaterThan(100000, array_column($recorded[1]['items'], null, 'id')['container:cam']['bytesAdded'], 'the first backup sent the folder');

        $this->configure(['config', 'media-kept']);
        self::assertSame(Worker::EXIT_OK, $worker->main(['purge', '--item', 'container:cam', '--folder', $this->media]));

        $history = $this->env->app->history->all();
        self::assertSame(['purge', 'success'], [$history[0]['type'], $history[0]['status']]);
        self::assertStringContainsString('removed from 2 backups', $history[0]['message']);

        $copies = $this->storedCopies();
        self::assertCount(2, $copies);
        self::assertSame(['config/settings.json', 'media-kept/x'], array_keys($copies[0]), 'only that folder went, not one with a similar name');
        self::assertSame(['{"a":1}', '{"a":2}'], [$copies[0]['config/settings.json'], $copies[1]['config/settings.json']], 'each backup keeps its own version of the rest');
        self::assertLessThan($before / 2, $this->restic()->stats()['bytes'], 'the space is freed');

        // The restore screen reads both backups, with the right folders and both containers.
        $api = new Api($this->env->app, function (array $args): void {
            $this->launched[] = $args;
        });
        $runs = $api->handle('runs', ['destinationId' => 'local'])['runs'];
        self::assertCount(2, $runs);
        foreach ($runs as $run) {
            $items = array_column($api->handle('run', ['destinationId' => 'local', 'snapshot' => $run['snapshot']])['items'], null, 'id');
            self::assertSame([$this->dir . '/config', $this->dir . '/media-kept'], $items['container:cam']['paths']);
            self::assertArrayHasKey('container:other', $items);
        }
        self::assertSame(2, count(array_unique(array_column($runs, 'time'))), 'each backup keeps its date');

        $others = static fn (array $runs): array => array_map(static fn (array $r): array => array_column($r['items'], null, 'id')['container:other'], $runs);
        self::assertSame($others($recorded), $others(array_slice($history, 1)), 'other items keep their figures');

        // This server's own record matches what is stored.
        $stored = array_column($this->restic()->snapshots([Restic::TAG, Restic::itemTag('container:cam')]), 'id');
        foreach (array_slice($history, 1) as $backup) {
            $cam = array_column($backup['items'], null, 'id')['container:cam'];
            self::assertContains($cam['snapshots']['local'], $stored);
            self::assertNotContains($this->media, $cam['paths']);
            self::assertLessThan(1000, $cam['bytesTotal']);
            self::assertLessThan(1000, $cam['bytesAdded'], 'what the removed folder added is no longer counted');
            self::assertContains($backup['destinations']['local']['manifest'], array_column($runs, 'snapshot'));
        }

        // A real restore of the newest backup brings the container back without the folder.
        file_put_contents($this->dir . '/config/settings.json', 'damaged');
        $api->handle('restore', ['destinationId' => 'local', 'snapshot' => $runs[0]['snapshot'], 'items' => ['container:cam']]);
        self::assertSame(Worker::EXIT_OK, $worker->main(array_slice($this->launched[0], 0)));
        self::assertSame('{"a":2}', file_get_contents($this->dir . '/config/settings.json'));

        // Asking again finds nothing to do, and the next backup works.
        self::assertSame(Worker::EXIT_OK, $worker->main(['purge', '--item', 'container:cam', '--folder', $this->media]));
        self::assertStringContainsString('No backup holds', $this->env->app->history->all()[0]['message']);
        sleep(1);
        self::assertSame(Worker::EXIT_OK, $this->backUp($worker));
        self::assertSame(['backup', 'success'], [$this->env->app->history->all()[0]['type'], $this->env->app->history->all()[0]['status']]);
        // Thinning out old backups still works on the ones that were changed, and the newest is whole.
        $after = $api->handle('runs', ['destinationId' => 'local'])['runs'];
        self::assertNotContains($after[0]['snapshot'], array_column($runs, 'snapshot'), 'the newest backup is the one just made');
        $newest = array_column($api->handle('run', ['destinationId' => 'local', 'snapshot' => $after[0]['snapshot']])['items'], null, 'id');
        self::assertSame([$this->dir . '/config', $this->dir . '/media-kept'], $newest['container:cam']['paths']);
    }

    /**
     * @return array<string,array{int}>
     */
    public static function interruptions(): array
    {
        return ['while saving the new index' => [0], 'while removing the old index' => [1], 'while removing the old copy' => [2]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('interruptions')]
    public function testARemovalThatWasInterruptedIsFinishedByRunningItAgain(int $failAt): void
    {
        $worker = new Worker($this->env->app);
        $this->configure(['config', 'media']);
        self::assertSame(Worker::EXIT_OK, $this->backUp($worker));
        $this->configure(['config']);

        $forgets = 0;
        $this->env->runner->onRun = function (array $argv) use (&$forgets, $failAt): void {
            if ($failAt === 0) {
                // The copy without the folder has been written; saving the index that points at it fails.
                $this->env->runner->failOn = in_array('--stdin-filename', $argv, true) ? 'manifest.json' : null;
            } elseif (in_array('forget', $argv, true)) {
                $this->env->runner->failOn = ++$forgets === $failAt ? 'forget' : null;
            }
        };
        $worker->main(['purge', '--item', 'container:cam', '--folder', $this->media]);
        $this->env->runner->onRun = null;
        $this->env->runner->failOn = null;
        self::assertContains($this->env->app->history->all()[0]['status'], ['failed', 'warning']);
        self::assertStringContainsString('run it again', $this->env->app->history->all()[0]['message']);

        // Whatever state that left, every backup listed can be read and restored: no index points at a copy that is gone.
        $api = new Api($this->env->app, function (array $args): void {
            $this->launched[] = $args;
        });
        $stored = array_column($this->restic()->snapshots([Restic::TAG, Restic::itemTag('container:cam')]), 'id');
        foreach ($api->handle('runs', ['destinationId' => 'local'])['runs'] as $run) {
            $doc = json_decode($this->restic()->dump($run['snapshot'], '/manifest.json'), true);
            $cam = array_column($doc['items'], null, 'id')['container:cam'];
            self::assertContains($cam['snapshot'], $stored);
        }
        file_put_contents($this->dir . '/config/settings.json', 'damaged');
        $runs = $api->handle('runs', ['destinationId' => 'local'])['runs'];
        $api->handle('restore', ['destinationId' => 'local', 'snapshot' => $runs[0]['snapshot'], 'items' => ['container:cam']]);
        self::assertSame(Worker::EXIT_OK, $worker->main($this->launched[0]));
        self::assertSame('{"a":1}', file_get_contents($this->dir . '/config/settings.json'));

        self::assertSame(Worker::EXIT_OK, $worker->main(['purge', '--item', 'container:cam', '--folder', $this->media]));
        self::assertCount(1, $api->handle('runs', ['destinationId' => 'local'])['runs'], 'one backup, listed once');
        $copies = $this->storedCopies();
        self::assertCount(1, $copies, 'and one copy of the container, without the folder. Stored: ' . json_encode(array_map(static fn (array $c): array => [substr($c['id'], 0, 8), $c['tags']], $this->restic()->snapshots([Restic::TAG, Restic::itemTag('container:cam')])))
            . ' History: ' . json_encode(array_map(static fn (array $r): string => $r['type'] . ' ' . $r['status'] . ' ' . $r['message'], $this->env->app->history->all())));
        self::assertSame(['config/settings.json'], array_keys($copies[0]));
        $backup = array_values(array_filter($this->env->app->history->all(), static fn (array $r): bool => $r['type'] === 'backup'))[0];
        $cam = array_column($backup['items'], null, 'id')['container:cam'];
        self::assertSame([$this->dir . '/config'], $cam['paths'], 'the button goes once it is true everywhere');
        self::assertLessThan(1000, $cam['bytesAdded'], 'what the folder added is no longer counted');
        self::assertSame($this->restic()->snapshots([Restic::TAG, Restic::itemTag('container:cam')])[0]['id'], $cam['snapshots']['local'], 'the record points at the copy that is stored');
    }

    public function testAFolderInsideOrAroundOneThatIsKeptIsNeverRemoved(): void
    {
        file_put_contents($this->dir . '/media/keep.txt', 'wanted');
        $worker = new Worker($this->env->app);
        // The whole container folder and its media folder were both saved.
        $this->env->config(['container:cam' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$this->dir, $this->media]]]);
        self::assertSame(Worker::EXIT_OK, $this->backUp($worker));
        $before = $this->storedCopies();
        $api = new Api($this->env->app, function (array $args): void {
            $this->launched[] = $args;
        });

        // Unticking the inner one: taking it out would leave a backup whose restore deletes the live media folder.
        $this->env->config(['container:cam' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$this->dir]]]);
        try {
            $api->handle('purgeFolder', ['itemId' => 'container:cam', 'path' => $this->media]);
            self::fail('refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('lies inside', $e->getMessage());
        }
        // Unticking the outer one: taking it out would take the inner folder's files with it.
        $this->env->config(['container:cam' => ['enabled' => true, 'mode' => 'stop', 'paths' => [$this->media]]]);
        try {
            $api->handle('purgeFolder', ['itemId' => 'container:cam', 'path' => $this->dir]);
            self::fail('refused');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->launched);
        }

        // Even asked for directly, a backup that holds both is left as it is.
        foreach ([$this->dir, $this->media] as $folder) {
            self::assertSame(Worker::EXIT_OK, $worker->main(['purge', '--item', 'container:cam', '--folder', $folder]));
            $last = $this->env->app->history->all()[0];
            self::assertSame('warning', $last['status']);
            self::assertStringContainsString('contains it or lies inside it', $last['message']);
        }
        self::assertSame($before, $this->storedCopies());
        self::assertSame('wanted', $before[0]['media/keep.txt']);
    }

    public function testTheOnlyFolderOfAnItemIsLeftAloneAndTheRequestIsChecked(): void
    {
        $worker = new Worker($this->env->app);
        $this->configure(['media']);
        self::assertSame(Worker::EXIT_OK, $this->backUp($worker));
        $api = new Api($this->env->app, function (array $args): void {
            $this->launched[] = $args;
        });

        try {
            $api->handle('purgeFolder', ['itemId' => 'container:cam', 'path' => $this->media]);
            self::fail('a folder still ticked must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('still ticked', $e->getMessage());
        }
        foreach ([['itemId' => 'flash', 'path' => '/boot'], ['itemId' => 'vm:Windows', 'path' => '/mnt/user/domains'], ['itemId' => 'container:cam', 'path' => 'media'],
            ['itemId' => 'container:cam', 'path' => '/a/../b'], ['itemId' => '--item', 'path' => '/x']] as $bad) {
            try {
                $api->handle('purgeFolder', $bad);
                self::fail('refused: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->launched);
            }
        }

        $this->configure(['config']);
        $api->handle('purgeFolder', ['itemId' => 'container:cam', 'path' => $this->media . '/']);
        self::assertSame([['purge', '--item', 'container:cam', '--folder', $this->media]], $this->launched);

        self::assertSame(Worker::EXIT_OK, $worker->main($this->launched[0]));
        $last = $this->env->app->history->all()[0];
        self::assertSame('warning', $last['status']);
        self::assertStringContainsString('only folder saved', $last['message']);
        self::assertArrayHasKey('media/clip[1].bin', $this->storedCopies()[0], 'that backup is untouched');
        $backup = array_values(array_filter($this->env->app->history->all(), static fn (array $r): bool => $r['type'] === 'backup'))[0];
        self::assertSame([$this->media], array_column($backup['items'], null, 'id')['container:cam']['paths'], 'and this server still knows the folder is in it');
    }
}
