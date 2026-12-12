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

    public const PER_PAGE = 50;

    /**
     * Daftar attempt satu kuis untuk halaman hasil guru.
     * @param array{status?:string,q?:string} $filter
     * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int}
     */
    public function forQuiz(int $quizId, array $filter, int $page): array
    {
        $where = 'a.quiz_id = ?';
        $params = [$quizId];
        if (in_array($filter['status'] ?? '', ['in_progress', 'submitted', 'graded'], true)) {
            $where .= ' AND a.status = ?';
            $params[] = $filter['status'];
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $where .= ' AND (u.name ILIKE ? OR u.username ILIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($params, $like, $like);
        }
        $from = "FROM quiz_attempts a JOIN users u ON u.id = a.user_id JOIN quizzes z ON z.id = a.quiz_id WHERE $where";
        $total = (int) $this->db->value("SELECT count(*) $from", $params);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $items = $this->db->all(
            "SELECT a.id, a.user_id, a.attempt_no, a.status, a.started_at, a.submitted_at, a.needs_grading, a.tab_violations,
                    u.name, u.username,
                    extract(epoch FROM (a.submitted_at - a.started_at))::int AS duration_sec,
                    CASE WHEN a.status = 'graded' AND a.max_sumgrades > 0
                         THEN greatest(0, a.sumgrades) / a.max_sumgrades * z.max_grade END AS grade
             $from ORDER BY lower(u.name), a.attempt_no LIMIT ? OFFSET ?",
            [...$params, self::PER_PAGE, ($page - 1) * self::PER_PAGE]
        );
        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return list<array{slot:int,name:string,count:int,total:int}> slot esai beserta jumlah jawaban yang belum dinilai */
    public function needingGrading(int $quizId): array
    {
        return array_map(fn ($r) => ['slot' => (int) $r['slot'], 'name' => (string) $r['name'], 'count' => (int) $r['count'], 'total' => (int) $r['total']], $this->db->all(
            "SELECT (e->>'slot')::int AS slot, string_agg(DISTINCT v.name, ' / ') AS name,
                    count(*) FILTER (WHERE aa.graded_by IS NULL AND aa.fraction IS NULL AND coalesce(aa.response, '{}') <> '{}') AS count,
                    count(*) AS total
             FROM quiz_attempts a
             CROSS JOIN LATERAL jsonb_array_elements(a.layout) e
             JOIN question_versions v ON v.id = (e->>'version_id')::bigint
             LEFT JOIN attempt_answers aa ON aa.attempt_id = a.id AND aa.slot = (e->>'slot')::int
             WHERE a.quiz_id = ? AND a.status <> 'in_progress' AND e->>'qtype' = 'essay'
             GROUP BY 1 ORDER BY 1",
            [$quizId]
        ));
    }

    /** @return list<array<string,mixed>> jawaban satu slot dari semua attempt yang sudah dikirim, urut nama siswa */
    public function answersForSlot(int $quizId, int $slot): array
    {
        $rows = $this->db->all(
            "SELECT a.id AS attempt_id, a.attempt_no, a.status, u.name, u.username,
                    (e->>'maxmark')::numeric AS maxmark, (e->>'qtype') AS qtype, (e->>'question_id')::bigint AS question_id,
                    (e->>'version_id')::bigint AS version_id, v.name AS question_name,
                    coalesce(aa.response, '{}') AS response, aa.mark, aa.fraction, aa.comment, aa.graded_by
             FROM quiz_attempts a
             JOIN users u ON u.id = a.user_id
             CROSS JOIN LATERAL jsonb_array_elements(a.layout) e
             JOIN question_versions v ON v.id = (e->>'version_id')::bigint
             LEFT JOIN attempt_answers aa ON aa.attempt_id = a.id AND aa.slot = (e->>'slot')::int
             WHERE a.quiz_id = ? AND a.status <> 'in_progress' AND (e->>'slot')::int = ?
             ORDER BY lower(u.name), a.attempt_no",
            [$quizId, $slot]
        );
        foreach ($rows as &$r) {
            $r['response'] = json_decode((string) $r['response'], true) ?: [];
        }
        return $rows;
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
