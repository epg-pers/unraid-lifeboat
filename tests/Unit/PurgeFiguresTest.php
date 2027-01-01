<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use Lifeboat\PurgeJob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a past backup is said to have sent once a folder has been taken out of it.
 */
final class PurgeFiguresTest extends TestCase
{
    /**
     * @param array<string,mixed> $item
     */
    #[DataProvider('items')]
    public function testWhatIsLeftCannotHaveSentMoreThanItHolds(array $item, int $expected): void
    {
        self::assertSame($expected, PurgeJob::addedAfterRemoval($item));
    }

    /**
     * @return iterable<string,array{array<string,mixed>,int}>
     */
    public static function items(): iterable
    {
        $one = ['r2' => 'a'];
        yield 'the backup that first sent the folder' => [['bytesAdded' => 9000000000, 'bytesTotal' => 40000000, 'snapshots' => $one], 40000000];
        yield 'a later backup that sent little' => [['bytesAdded' => 2000000, 'bytesTotal' => 40000000, 'snapshots' => $one], 2000000];
        yield 'two destinations hold a copy each' => [['bytesAdded' => 9000, 'bytesTotal' => 100, 'snapshots' => $one + ['nas' => 'b']], 200];
        yield 'the image is counted on top' => [['bytesAdded' => 9000, 'bytesTotal' => 100, 'snapshots' => $one, 'imageSnapshots' => $one, 'imageBytesAdded' => 3000], 3100];
        yield 'an older backup with an image of unknown size is left alone' => [['bytesAdded' => 9000, 'bytesTotal' => 100, 'snapshots' => $one, 'imageSnapshots' => $one], 9000];
    }

    public function testABackupNoLongerInStorageStopsCountingTheFolderToo(): void
    {
        $run = static fn (string $id, int $total, int $added, array $paths, string $status = 'success'): array => ['id' => $id, 'type' => 'backup', 'items' => [
            ['id' => 'container:cam', 'status' => $status, 'paths' => $paths, 'bytesTotal' => $total, 'bytesAdded' => $added, 'snapshots' => ['r2' => $id]],
            ['id' => 'container:other', 'status' => 'success', 'paths' => ['/media'], 'bytesTotal' => 9000, 'bytesAdded' => 9000, 'snapshots' => ['r2' => $id]]]];
        $runs = [
            $run('failed', 7000, 0, ['/config'], 'failed'),
            $run('newer', 120, 20, ['/config']),
            $run('measured', 5000, 4000, ['/config', '/media']),
            $run('kept', 5000, 4000, ['/media']),
            $run('thinned', 5000, 4500, ['/config', '/media']),
        ];
        $after = PurgeJob::afterRemoval($runs, 'container:cam', '/media', ['kept' => true], ['measured' => 100]);
        $cam = array_column(array_map(static fn (array $r): array => ['id' => $r['id'], 'figures' => [$r['items'][0]['bytesTotal'], $r['items'][0]['bytesAdded']]], $after), 'figures', 'id');
        self::assertSame(['failed' => [7000, 0], 'newer' => [120, 20], 'measured' => [100, 100], 'kept' => [5000, 4000], 'thinned' => [120, 120]], $cam);
        self::assertSame(array_column(array_column($runs, 'items'), 1), array_column(array_column($after, 'items'), 1), 'other items are left alone');

        // With nothing to compare with, the figures stay as they are.
        $alone = PurgeJob::afterRemoval([$runs[4]], 'container:cam', '/media', [], []);
        self::assertSame([['/config'], 5000, 4500], [$alone[0]['items'][0]['paths'], $alone[0]['items'][0]['bytesTotal'], $alone[0]['items'][0]['bytesAdded']]);
    }
}
