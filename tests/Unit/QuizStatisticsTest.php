<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Quiz\QuizStatistics;
use PHPUnit\Framework\TestCase;

final class QuizStatisticsTest extends TestCase
{
    private static function a(float $total, array $slots): array
    {
        return ['total' => $total, 'slots' => $slots];
    }

    public function test_facility_and_discrimination_with_four_attempts(): void
    {
        // n = 4 → kelompok atas/bawah = round(4 × 0,27) = 1 attempt (total 10 vs total 1).
        $r = QuizStatistics::compute([
            self::a(10, [1 => ['mark' => 1.0, 'maxmark' => 1.0], 2 => ['mark' => 1.0, 'maxmark' => 2.0], 3 => ['mark' => 0.0, 'maxmark' => 0.0], 4 => ['mark' => null, 'maxmark' => 1.0]]),
            self::a(7, [1 => ['mark' => 0.0, 'maxmark' => 1.0], 2 => ['mark' => 2.0, 'maxmark' => 2.0], 3 => ['mark' => 0.0, 'maxmark' => 0.0], 4 => ['mark' => 1.0, 'maxmark' => 1.0]]),
            self::a(1, [1 => ['mark' => 0.0, 'maxmark' => 1.0], 2 => ['mark' => 2.0, 'maxmark' => 2.0], 3 => ['mark' => 0.0, 'maxmark' => 0.0], 4 => ['mark' => null, 'maxmark' => 1.0]]),
            self::a(5, [1 => ['mark' => 0.0, 'maxmark' => 1.0], 2 => ['mark' => 2.0, 'maxmark' => 2.0], 3 => ['mark' => 0.0, 'maxmark' => 0.0], 4 => ['mark' => null, 'maxmark' => 1.0]]),
        ]);
        self::assertSame(4, $r['count']);
        self::assertSame([1, 2, 4], array_keys($r['slots']), 'slot bobot 0 dilewati');
        // slot 1 hanya benar di kelompok atas
        self::assertEqualsWithDelta(25.0, $r['slots'][1]['facility'], 1e-9);
        self::assertEqualsWithDelta(1.0, $r['slots'][1]['discrimination'], 1e-9);
        self::assertSame(4, $r['slots'][1]['count']);
        // slot 2: atas 0,5, bawah 1 → D = −0,5
        self::assertEqualsWithDelta(87.5, $r['slots'][2]['facility'], 1e-9);
        self::assertEqualsWithDelta(-0.5, $r['slots'][2]['discrimination'], 1e-9);
        // slot 4: mark kosong dihitung 0
        self::assertEqualsWithDelta(25.0, $r['slots'][4]['facility'], 1e-9);
        self::assertEqualsWithDelta(0.0, $r['slots'][4]['discrimination'], 1e-9);
    }

    public function test_group_size_is_27_percent_of_attempts(): void
    {
        // n = 10 → kelompok = round(2,7) = 3; slot benar tepat di 3 total tertinggi → D = 1.
        $attempts = [];
        for ($i = 1; $i <= 10; $i++) {
            $attempts[] = self::a($i, [1 => ['mark' => $i >= 8 ? 1.0 : 0.0, 'maxmark' => 1.0], 2 => ['mark' => $i >= 7 ? 1.0 : 0.0, 'maxmark' => 1.0]]);
        }
        $r = QuizStatistics::compute($attempts);
        self::assertEqualsWithDelta(30.0, $r['slots'][1]['facility'], 1e-9);
        self::assertEqualsWithDelta(1.0, $r['slots'][1]['discrimination'], 1e-9);
        self::assertEqualsWithDelta(40.0, $r['slots'][2]['facility'], 1e-9);
        self::assertEqualsWithDelta(1.0, $r['slots'][2]['discrimination'], 1e-9);
    }

    public function test_single_attempt_has_no_discrimination(): void
    {
        $r = QuizStatistics::compute([self::a(1, [1 => ['mark' => 0.5, 'maxmark' => 1.0]])]);
        self::assertSame(1, $r['count']);
        self::assertEqualsWithDelta(50.0, $r['slots'][1]['facility'], 1e-9);
        self::assertNull($r['slots'][1]['discrimination']);
    }

    public function test_no_attempts(): void
    {
        self::assertSame(['count' => 0, 'slots' => []], QuizStatistics::compute([]));
    }
}
