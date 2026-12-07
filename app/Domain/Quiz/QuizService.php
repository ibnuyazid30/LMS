<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Domain\Course\CourseItemRepository;
use App\Domain\Question\HtmlSanitizer;
use App\Domain\User\PasswordHasher;
use App\Infra\Db;

/** Membuat, mengubah, dan menghapus kuis (beserta item kuis di topik). */
final class QuizService
{
    public function __construct(
        private Db $db,
        private CourseItemRepository $items,
        private HtmlSanitizer $sanitizer,
        private PasswordHasher $hasher,
    ) {
    }

    /** @param array<string,mixed> $settings hasil QuizSettings::fromForm */
    public function create(int $courseId, int $sectionId, array $settings, bool $visible, int $userId): int
    {
        if (!$this->db->value('SELECT 1 FROM sections WHERE id = ? AND course_id = ?', [$sectionId, $courseId])) {
            throw new \DomainException('Topik tidak valid untuk kelas ini.');
        }
        return $this->db->tx(function () use ($courseId, $sectionId, $settings, $visible, $userId) {
            $id = $this->db->insert('quizzes', ['course_id' => $courseId, 'created_by' => $userId ?: null] + $this->row($settings));
            $this->items->append($courseId, $sectionId, 'quiz', $id, $visible);
            return $id;
        });
    }

    public function update(int $quizId, array $settings, bool $visible): void
    {
        $this->db->tx(function () use ($quizId, $settings, $visible) {
            $this->db->update('quizzes', $this->row($settings), ['id' => $quizId]);
            $this->db->exec('UPDATE quizzes SET version = version + 1, updated_at = now() WHERE id = ?', [$quizId]);
            $this->db->exec('UPDATE course_items SET visible = ? WHERE quiz_id = ?', [$visible ? 't' : 'f', $quizId]);
        });
    }

    public function delete(int $quizId): void
    {
        $this->db->exec('DELETE FROM quizzes WHERE id = ?', [$quizId]);
    }

    public function deleteForCourse(int $courseId): void
    {
        $this->db->exec('DELETE FROM quizzes WHERE course_id = ?', [$courseId]);
    }

    public function deleteForSection(int $sectionId): void
    {
        $this->db->exec('DELETE FROM quizzes WHERE id IN (SELECT quiz_id FROM course_items WHERE section_id = ? AND quiz_id IS NOT NULL)', [$sectionId]);
    }

    public function hasAttempts(int $quizId): bool
    {
        return (bool) $this->db->value('SELECT 1 FROM quiz_attempts WHERE quiz_id = ? LIMIT 1', [$quizId]);
    }

    /** Pengaturan → kolom tabel quizzes. Sandi: null = tidak diubah, '' = dihapus. */
    private function row(array $s): array
    {
        $row = [
            'title' => $s['title'],
            'intro' => $this->sanitizer->clean((string) $s['intro']),
            'time_open' => $s['time_open'],
            'time_close' => $s['time_close'],
            'time_limit_sec' => $s['time_limit_sec'],
            'attempts_allowed' => $s['attempts_allowed'],
            'grade_method' => $s['grade_method'],
            'shuffle_questions' => $s['shuffle_questions'],
            'shuffle_answers' => $s['shuffle_answers'],
            'questions_per_page' => $s['questions_per_page'],
            'review_options' => $s['review_options'],
            'max_grade' => $s['max_grade'],
            'ip_subnets' => $s['ip_subnets'],
            'tab_policy' => $s['tab_policy'],
            'tab_limit' => $s['tab_limit'],
        ];
        if ($s['password'] !== null) {
            $row['password_hash'] = $s['password'] === '' ? null : $this->hasher->hash($s['password']);
        }
        return $row;
    }
}
