<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Quiz\QuizSettings;
use App\Domain\Quiz\ReviewPolicy;
use PHPUnit\Framework\TestCase;

final class ReviewPolicyTest extends TestCase
{
    private const NONE = ['responses' => false, 'marks' => false, 'correct' => false, 'feedback' => false];

    private static function quiz(?string $close = null): array
    {
        return ['time_close' => $close, 'review_options' => QuizSettings::DEFAULT_REVIEW];
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-10 08:00:00+07:00');
    }

    public function test_nothing_during_attempt(): void
    {
        self::assertSame(self::NONE, ReviewPolicy::forStudent(self::quiz(), ['status' => 'in_progress'], self::now()));
    }

    public function test_after_submit_before_close(): void
    {
        self::assertSame(QuizSettings::DEFAULT_REVIEW['after_submit'], ReviewPolicy::forStudent(self::quiz('2026-12-10 09:00:00+07'), ['status' => 'graded'], self::now()));
        self::assertSame(QuizSettings::DEFAULT_REVIEW['after_submit'], ReviewPolicy::forStudent(self::quiz(), ['status' => 'submitted'], self::now()));
    }

    public function test_after_close(): void
    {
        self::assertSame(QuizSettings::DEFAULT_REVIEW['after_close'], ReviewPolicy::forStudent(self::quiz('2026-12-10 07:59:00+07'), ['status' => 'graded'], self::now()));
    }

    public function test_teacher_sees_all(): void
    {
        self::assertSame(['responses' => true, 'marks' => true, 'correct' => true, 'feedback' => true], ReviewPolicy::ALL);
    }
}
