<?php
declare(strict_types=1);

namespace Tests\Integration\Quiz;

use App\Domain\Quiz\QuizGrades;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

final class QuizGradesTest extends HttpTestCase
{
    use QuizFixtures;

    private int $quiz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse();
        $this->quiz = $this->quiz();
        foreach ([40, 80, 60] as $i => $sum) {
            $this->attempt($i + 1, $sum);
        }
        // Attempt yang belum selesai dinilai tidak ikut dihitung.
        $this->attempt(4, 100, 'submitted');
    }

    private function attempt(int $no, float $sum, string $status = 'graded', ?int $user = null): void
    {
        $this->db->insert('quiz_attempts', ['quiz_id' => $this->quiz, 'user_id' => $user ?? $this->student['id'], 'attempt_no' => $no,
            'status' => $status, 'layout' => '[]', 'question_version_ids' => '{}', 'max_sumgrades' => 100, 'sumgrades' => $sum]);
    }

    private function grade(string $method, ?float $max = null): ?float
    {
        $this->db->exec('UPDATE quizzes SET grade_method = ?, max_grade = coalesce(?, max_grade) WHERE id = ?', [$method, $max, $this->quiz]);
        $this->svc(QuizGrades::class)->recompute($this->quiz, (int) $this->student['id']);
        $v = $this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ? AND user_id = ?', [$this->quiz, $this->student['id']]);
        return $v === null ? null : (float) $v;
    }

    public function test_grade_methods(): void
    {
        self::assertSame(80.0, $this->grade('highest'));
        self::assertSame(60.0, $this->grade('average'));
        self::assertSame(40.0, $this->grade('first'));
        self::assertSame(60.0, $this->grade('last'));
    }

    public function test_max_grade_scales(): void
    {
        self::assertSame(8.0, $this->grade('highest', 10));
    }

    public function test_negative_sum_clamped_and_whole_quiz_recompute(): void
    {
        $other = $this->enrolStudent();
        $this->attempt(1, -20, 'graded', (int) $other['id']);
        $this->svc(QuizGrades::class)->recompute($this->quiz);
        self::assertSame(0.0, (float) $this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ? AND user_id = ?', [$this->quiz, $other['id']]));
        self::assertSame(80.0, (float) $this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ? AND user_id = ?', [$this->quiz, $this->student['id']]));
    }

    public function test_row_removed_without_graded_attempts(): void
    {
        $this->grade('highest');
        $this->db->exec("UPDATE quiz_attempts SET status = 'submitted' WHERE quiz_id = ?", [$this->quiz]);
        self::assertNull($this->grade('highest'));
    }
}
