<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Infra\Db;

/** Nilai akhir kuis per siswa (quiz_grades) dari attempt yang sudah selesai dinilai. */
final class QuizGrades
{
    public function __construct(private Db $db)
    {
    }

    public function recompute(int $quizId, ?int $userId = null): void
    {
        $userCond = $userId === null ? '' : ' AND a.user_id = ' . (int) $userId;
        $this->db->tx(function () use ($quizId, $userCond) {
            $this->db->exec(
                "WITH g AS (
                    SELECT a.user_id, a.attempt_no,
                           CASE WHEN a.max_sumgrades > 0 THEN greatest(0, coalesce(a.sumgrades, 0)) / a.max_sumgrades * z.max_grade ELSE 0 END AS grade,
                           z.grade_method
                    FROM quiz_attempts a JOIN quizzes z ON z.id = a.quiz_id
                    WHERE a.quiz_id = ? AND a.status = 'graded'$userCond
                 ), agg AS (
                    SELECT user_id, CASE min(grade_method)
                        WHEN 'highest' THEN max(grade)
                        WHEN 'average' THEN avg(grade)
                        WHEN 'first' THEN (array_agg(grade ORDER BY attempt_no))[1]
                        ELSE (array_agg(grade ORDER BY attempt_no DESC))[1] END AS grade
                    FROM g GROUP BY user_id
                 )
                 INSERT INTO quiz_grades (quiz_id, user_id, grade, updated_at)
                 SELECT ?, user_id, round(grade, 5), now() FROM agg
                 ON CONFLICT (quiz_id, user_id) DO UPDATE SET grade = EXCLUDED.grade, updated_at = now()",
                [$quizId, $quizId]
            );
            $this->db->exec(
                "DELETE FROM quiz_grades qg WHERE qg.quiz_id = ?" . str_replace('a.user_id', 'qg.user_id', $userCond) . "
                   AND NOT EXISTS (SELECT 1 FROM quiz_attempts a WHERE a.quiz_id = qg.quiz_id AND a.user_id = qg.user_id AND a.status = 'graded')",
                [$quizId]
            );
        });
    }
}
