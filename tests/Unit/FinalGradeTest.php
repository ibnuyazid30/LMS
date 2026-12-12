<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Grade\FinalGrade;
use PHPUnit\Framework\TestCase;

final class FinalGradeTest extends TestCase
{
    private static function cols(array $pairs): array
    {
        return array_map(static fn ($p) => ['pct' => $p[0], 'weight' => (float) $p[1]], $pairs);
    }

    public function test_weighted_average(): void
    {
        self::assertSame(84.5, FinalGrade::compute(self::cols([[80.0, 30], [90.0, 20], [85.0, 50]]), false));
    }

    public function test_empty_is_skipped_by_default(): void
    {
        self::assertSame(80.0, FinalGrade::compute(self::cols([[80.0, 1], [null, 1]]), false));
    }

    public function test_empty_counts_as_zero_when_enabled(): void
    {
        self::assertSame(40.0, FinalGrade::compute(self::cols([[80.0, 1], [null, 1]]), true));
    }

    public function test_nothing_counted_is_null(): void
    {
        self::assertNull(FinalGrade::compute(self::cols([[80.0, 0], [90.0, 0]]), false));
        self::assertNull(FinalGrade::compute(self::cols([[null, 1], [null, 2]]), false));
        self::assertNull(FinalGrade::compute([], true));
    }

    public function test_rounding_to_two_decimals(): void
    {
        self::assertSame(74.33, FinalGrade::compute(self::cols([[80.5, 1], [62.5, 1], [80.0, 1]]), false));
    }

    public function test_remark(): void
    {
        self::assertSame('Tuntas', FinalGrade::remark(75.0, 75.0));
        self::assertSame('Belum tuntas', FinalGrade::remark(74.99, 75.0));
        self::assertSame('', FinalGrade::remark(null, 75.0));
    }
}
