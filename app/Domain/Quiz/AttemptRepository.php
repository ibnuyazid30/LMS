<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Infra\Db;

final class AttemptRepository
{
    public function __construct(private Db $db)
    {
    }

    public function find(int $id): ?array
    {
        return self::decode($this->db->one('SELECT * FROM quiz_attempts WHERE id = ?', [$id]));
    }

    public function openFor(int $quizId, int $userId): ?array
    {
        return self::decode($this->db->one("SELECT * FROM quiz_attempts WHERE quiz_id = ? AND user_id = ? AND status = 'in_progress'", [$quizId, $userId]));
    }

    public function countFor(int $quizId, int $userId): int
    {
        return (int) $this->db->value('SELECT count(*) FROM quiz_attempts WHERE quiz_id = ? AND user_id = ?', [$quizId, $userId]);
    }

    /** @return list<array<string,mixed>> attempt milik siswa untuk kuis ini, terbaru dulu */
    public function forUser(int $quizId, int $userId): array
    {
        return array_map(fn ($r) => self::decode($r), $this->db->all(
            'SELECT * FROM quiz_attempts WHERE quiz_id = ? AND user_id = ? ORDER BY attempt_no DESC', [$quizId, $userId]));
    }

    /** @return array<int, array<string,mixed>> slot => baris jawaban (response ter-decode) */
    public function answers(int $attemptId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT * FROM attempt_answers WHERE attempt_id = ? ORDER BY slot', [$attemptId]) as $r) {
            $r['response'] = json_decode((string) $r['response'], true) ?: [];
            $out[(int) $r['slot']] = $r;
        }
        return $out;
    }

    private static function decode(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $row['layout'] = json_decode((string) $row['layout'], true) ?: [];
        return $row;
    }
}
