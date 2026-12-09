<?php

declare(strict_types=1);

namespace App\Tests\Progression;

use App\Progression\ProgressionRecordBoard;
use PHPUnit\Framework\TestCase;

final class ProgressionRecordBoardTest extends TestCase
{
    public function testDurationKeepsTheTwoLargestUnits(): void
    {
        self::assertSame('40 s', ProgressionRecordBoard::duration(40));
        self::assertSame('12 min', ProgressionRecordBoard::duration(12 * 60 + 5));
        self::assertSame('2 h', ProgressionRecordBoard::duration(7200));
        self::assertSame('2 h 15 min', ProgressionRecordBoard::duration(8100));
        self::assertSame('3 j', ProgressionRecordBoard::duration(3 * 86400 + 59));
        self::assertSame('3 j 4 h', ProgressionRecordBoard::duration(3 * 86400 + 4 * 3600 + 600));
    }
}
