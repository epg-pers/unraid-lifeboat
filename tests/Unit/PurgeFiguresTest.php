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
}
