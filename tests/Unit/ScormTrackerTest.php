<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Material\Scorm\ScormTracker;
use PHPUnit\Framework\TestCase;

final class ScormTrackerTest extends TestCase
{
    public function test_grade_prefers_scaled_score(): void
    {
        self::assertSame(85.0, ScormTracker::grade(['cmi.score.scaled' => '0.85', 'cmi.score.raw' => '3'], '2004'));
    }

    public function test_grade_from_raw_and_max(): void
    {
        self::assertSame(80.0, ScormTracker::grade(['cmi.core.score.raw' => '8', 'cmi.core.score.max' => '10'], '1.2'));
    }

    public function test_grade_raw_without_bounds_is_percentage(): void
    {
        self::assertSame(45.0, ScormTracker::grade(['cmi.core.score.raw' => '45'], '1.2'));
    }

    public function test_grade_is_clamped_to_100(): void
    {
        self::assertSame(100.0, ScormTracker::grade(['cmi.core.score.raw' => '120'], '1.2'));
    }

    public function test_grade_without_score_is_null(): void
    {
        self::assertNull(ScormTracker::grade(['cmi.core.lesson_status' => 'completed'], '1.2'));
        self::assertNull(ScormTracker::grade(['cmi.core.score.raw' => ''], '1.2'));
    }

    public function test_status_scorm12(): void
    {
        self::assertSame('passed', ScormTracker::status(['cmi.core.lesson_status' => 'passed'], '1.2'));
    }

    public function test_status_2004_success_wins_over_completion(): void
    {
        self::assertSame('failed', ScormTracker::status(['cmi.completion_status' => 'completed', 'cmi.success_status' => 'failed'], '2004'));
    }

    public function test_status_2004_completion_only(): void
    {
        self::assertSame('incomplete', ScormTracker::status(['cmi.completion_status' => 'incomplete', 'cmi.success_status' => 'unknown'], '2004'));
    }

    public function test_seconds_scorm12_timespan(): void
    {
        self::assertSame(3723, ScormTracker::seconds('0001:02:03.50'));
    }

    public function test_seconds_iso8601(): void
    {
        self::assertSame(3723, ScormTracker::seconds('PT1H2M3.5S'));
        self::assertSame(86460, ScormTracker::seconds('P1DT1M'));
    }

    public function test_seconds_garbage_is_zero(): void
    {
        self::assertSame(0, ScormTracker::seconds('sebentar'));
        self::assertSame(0, ScormTracker::seconds(''));
    }
}
