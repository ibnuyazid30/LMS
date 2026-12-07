<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

/** Apa yang boleh dilihat siswa di tinjauan attempt, menurut review_options kuis. */
final class ReviewPolicy
{
    public const NONE = ['responses' => false, 'marks' => false, 'correct' => false, 'feedback' => false];
    public const ALL = ['responses' => true, 'marks' => true, 'correct' => true, 'feedback' => true];

    /** @return array{responses:bool,marks:bool,correct:bool,feedback:bool} */
    public static function forStudent(array $quiz, array $attempt, \DateTimeImmutable $now): array
    {
        if (($attempt['status'] ?? 'in_progress') === 'in_progress') {
            return self::NONE;
        }
        $closed = !empty($quiz['time_close']) && $now >= new \DateTimeImmutable((string) $quiz['time_close']);
        $opts = is_array($quiz['review_options'] ?? null) ? $quiz['review_options'] : QuizSettings::DEFAULT_REVIEW;
        $set = $opts[$closed ? 'after_close' : 'after_submit'] ?? [];
        $out = [];
        foreach (self::NONE as $k => $_) {
            $out[$k] = !empty($set[$k]);
        }
        return $out;
    }
}
