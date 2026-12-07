<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Infra\Db;

/** Baca kuis dan susunan soalnya. */
final class QuizRepository
{
    private const SELECT = 'SELECT q.*, ci.visible, ci.section_id, ci.id AS item_id
        FROM quizzes q LEFT JOIN course_items ci ON ci.quiz_id = q.id';

    public function __construct(private Db $db)
    {
    }

    public function findInCourse(int $courseId, int $quizId): ?array
    {
        return self::decode($this->db->one(self::SELECT . ' WHERE q.id = ? AND q.course_id = ?', [$quizId, $courseId]));
    }

    public function find(int $quizId): ?array
    {
        return self::decode($this->db->one(self::SELECT . ' WHERE q.id = ?', [$quizId]));
    }

    /**
     * Slot kuis berurutan, dengan nama/tipe soal (versi terkini) atau nama kategori untuk slot acak.
     * @return list<array<string,mixed>>
     */
    public function slots(int $quizId): array
    {
        return $this->db->all(
            'SELECT s.*, v.name AS question_name, v.qtype, c.name AS category_name
             FROM quiz_slots s
             LEFT JOIN questions qq ON qq.id = s.question_id
             LEFT JOIN question_versions v ON v.id = qq.current_version_id
             LEFT JOIN question_categories c ON c.id = s.random_category_id
             WHERE s.quiz_id = ? ORDER BY s.position, s.id',
            [$quizId]
        );
    }

    private static function decode(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $row['review_options'] = self::review(json_decode((string) $row['review_options'], true));
        $row['visible'] = (bool) ($row['visible'] ?? false);
        return $row;
    }

    /** jsonb tidak menjaga urutan kunci: susun ulang mengikuti DEFAULT_REVIEW, isi yang hilang dari default. */
    private static function review(mixed $stored): array
    {
        $out = QuizSettings::DEFAULT_REVIEW;
        foreach ($out as $when => $keys) {
            foreach ($keys as $k => $v) {
                if (is_array($stored) && isset($stored[$when][$k])) {
                    $out[$when][$k] = (bool) $stored[$when][$k];
                }
            }
        }
        return $out;
    }
}
