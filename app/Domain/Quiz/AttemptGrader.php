<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Domain\Question\QuestionService;
use App\Infra\Db;

/** Menilai attempt yang sudah dikirim (otomatis) dan menyimpan nilai manual guru. */
final class AttemptGrader
{
    /** @var array<int, array<string,mixed>> soal per version_id (versi tidak pernah berubah) */
    private array $cache = [];

    public function __construct(
        private Db $db,
        private AttemptRepository $attempts,
        private QuestionService $questions,
        private QuizGrades $grades,
    ) {
    }

    public function grade(int $attemptId): void
    {
        $attempt = $this->attempts->find($attemptId);
        if ($attempt === null || $attempt['status'] === 'in_progress') {
            return;
        }
        $answers = $this->attempts->answers($attemptId);
        $sum = 0.0;
        $pending = false;
        $this->db->tx(function () use ($attempt, $answers, &$sum, &$pending) {
            foreach ($attempt['layout'] as $s) {
                $slot = (int) $s['slot'];
                $row = $answers[$slot] ?? null;
                $maxmark = (float) $s['maxmark'];
                if ($row !== null && $row['graded_by'] !== null) {
                    $sum += (float) $row['mark'];
                    continue;
                }
                $response = $row['response'] ?? [];
                $q = $this->question((int) $s['question_id'], (int) $s['version_id']);
                $fraction = Grader::grade($q, $response);
                if ($fraction === null) {
                    if ($s['qtype'] === 'description') {
                        continue;
                    }
                    if (Grader::isAnswered($s['qtype'], $response)) {
                        $pending = true;
                        continue;
                    }
                    $fraction = 0.0;
                }
                $mark = round($fraction * $maxmark, 7);
                $sum += $mark;
                $this->db->exec(
                    "INSERT INTO attempt_answers (attempt_id, slot, response, seq, fraction, mark) VALUES (?, ?, '{}', 0, ?, ?)
                     ON CONFLICT (attempt_id, slot) DO UPDATE SET fraction = EXCLUDED.fraction, mark = EXCLUDED.mark
                     WHERE attempt_answers.graded_by IS NULL",
                    [(int) $attempt['id'], $slot, $fraction, $mark]
                );
            }
            $this->db->exec(
                'UPDATE quiz_attempts SET sumgrades = ?, needs_grading = ?, status = ? WHERE id = ?',
                [round($sum, 7), $pending ? 't' : 'f', $pending ? 'submitted' : 'graded', (int) $attempt['id']]
            );
        });
        $this->grades->recompute((int) $attempt['quiz_id'], (int) $attempt['user_id']);
    }

    public function setManualMark(int $attemptId, int $slot, float $mark, string $comment, int $graderId): void
    {
        $attempt = $this->attempts->find($attemptId) ?? throw new \DomainException('Attempt tidak ditemukan.');
        if ($attempt['status'] === 'in_progress') {
            throw new \DomainException('Attempt masih dikerjakan.');
        }
        $layout = array_column($attempt['layout'], null, 'slot');
        $s = $layout[$slot] ?? throw new \DomainException('Soal tidak ditemukan di attempt ini.');
        $max = (float) $s['maxmark'];
        if (!is_finite($mark) || $mark < 0 || $mark > $max + 1e-9) {
            throw new \DomainException(sprintf('Nilai harus antara 0 dan %s.', rtrim(rtrim(number_format($max, 2, ',', ''), '0'), ',')));
        }
        $fraction = $max > 0 ? $mark / $max : 0.0;
        $this->db->exec(
            "INSERT INTO attempt_answers (attempt_id, slot, response, seq, fraction, mark, comment, graded_by, graded_at)
             VALUES (?, ?, '{}', 0, ?, ?, ?, ?, now())
             ON CONFLICT (attempt_id, slot) DO UPDATE SET fraction = EXCLUDED.fraction, mark = EXCLUDED.mark,
                comment = EXCLUDED.comment, graded_by = EXCLUDED.graded_by, graded_at = EXCLUDED.graded_at",
            [$attemptId, $slot, round($fraction, 7), round($mark, 7), mb_substr($comment, 0, 10000), $graderId]
        );
        $this->grade($attemptId);
    }

    private function question(int $questionId, int $versionId): array
    {
        if (!isset($this->cache[$versionId])) {
            if (count($this->cache) >= 500) {
                $this->cache = [];
            }
            $this->cache[$versionId] = $this->questions->load($questionId, $versionId);
        }
        return $this->cache[$versionId];
    }
}
