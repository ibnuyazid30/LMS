<?php
declare(strict_types=1);

namespace App\Domain\Course;

use App\Infra\Db;

final class CohortRepository
{
    public function __construct(private Db $db)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM cohorts WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByCode(string $code): ?array
    {
        return $this->db->one('SELECT * FROM cohorts WHERE code = ?', [CourseRepository::normalizeCode($code)]);
    }

    public function codeExists(string $code, ?int $ignoreId = null): bool
    {
        return (bool) $this->db->value('SELECT 1 FROM cohorts WHERE code = ? AND id <> ?', [CourseRepository::normalizeCode($code), $ignoreId ?? 0]);
    }

    public function create(array $data): int
    {
        return $this->db->insert('cohorts', [
            'code' => CourseRepository::normalizeCode((string) $data['code']),
            'name' => trim((string) $data['name']),
            'academic_year' => ($data['academic_year'] ?? '') !== '' ? $data['academic_year'] : null,
        ]);
    }

    public function update(int $id, array $data): void
    {
        $this->db->update('cohorts', [
            'code' => CourseRepository::normalizeCode((string) $data['code']),
            'name' => trim((string) $data['name']),
            'academic_year' => ($data['academic_year'] ?? '') !== '' ? $data['academic_year'] : null,
        ], ['id' => $id]);
    }

    public function delete(int $id): void
    {
        // Enrol dari rombel ini ikut dilepas dari setiap kelas yang terhubung.
        $this->db->tx(function (Db $db) use ($id) {
            $db->exec(
                "DELETE FROM course_members m USING course_cohorts cc, cohort_members cm
                 WHERE cc.cohort_id = ? AND cm.cohort_id = cc.cohort_id
                   AND m.course_id = cc.course_id AND m.user_id = cm.user_id AND m.source = 'cohort'
                   AND NOT EXISTS (SELECT 1 FROM course_cohorts c2 JOIN cohort_members o ON o.cohort_id = c2.cohort_id
                                   WHERE c2.course_id = m.course_id AND o.user_id = m.user_id AND c2.cohort_id <> cc.cohort_id)",
                [$id]
            );
            $db->exec('DELETE FROM cohorts WHERE id = ?', [$id]);
        });
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->db->all(
            'SELECT h.*, (SELECT count(*) FROM cohort_members m WHERE m.cohort_id = h.id) AS members
             FROM cohorts h ORDER BY h.academic_year DESC NULLS LAST, h.code'
        );
    }

    /** @return list<array<string,mixed>> */
    public function members(int $cohortId): array
    {
        return $this->db->all(
            'SELECT u.id, u.username, u.name FROM cohort_members m JOIN users u ON u.id = m.user_id
             WHERE m.cohort_id = ? ORDER BY u.name',
            [$cohortId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function courses(int $cohortId): array
    {
        return $this->db->all(
            'SELECT c.id, c.code, c.name FROM course_cohorts cc JOIN courses c ON c.id = cc.course_id
             WHERE cc.cohort_id = ? ORDER BY c.code',
            [$cohortId]
        );
    }
}
