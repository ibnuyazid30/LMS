<?php
declare(strict_types=1);

namespace App\Domain\Course;

use App\Infra\Db;

final class CourseRepository
{
    public function __construct(private Db $db)
    {
    }

    public static function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM courses WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByCode(string $code): ?array
    {
        return $this->db->one('SELECT * FROM courses WHERE code = ?', [self::normalizeCode($code)]);
    }

    public function codeExists(string $code, ?int $ignoreId = null): bool
    {
        return (bool) $this->db->value('SELECT 1 FROM courses WHERE code = ? AND id <> ?', [self::normalizeCode($code), $ignoreId ?? 0]);
    }

    /** @param array{code:string,name:string,description?:string,academic_year?:?string} $data */
    public function create(array $data): int
    {
        return $this->db->insert('courses', [
            'code' => self::normalizeCode($data['code']),
            'name' => trim($data['name']),
            'description' => trim($data['description'] ?? ''),
            'academic_year' => ($data['academic_year'] ?? '') !== '' ? $data['academic_year'] : null,
        ]);
    }

    public function update(int $id, array $data): void
    {
        $this->db->update('courses', [
            'code' => self::normalizeCode($data['code']),
            'name' => trim($data['name']),
            'description' => trim($data['description'] ?? ''),
            'academic_year' => ($data['academic_year'] ?? '') !== '' ? $data['academic_year'] : null,
            'updated_at' => new \DateTimeImmutable(),
        ], ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->exec('DELETE FROM courses WHERE id = ?', [$id]);
    }

    /** @return array<string,string> field => pesan */
    public static function validate(array $in): array
    {
        $errors = [];
        if (!preg_match('/^[A-Za-z0-9._-]{1,40}$/', trim((string) ($in['code'] ?? '')))) {
            $errors['code'] = 'Kode 1–40 karakter: huruf, angka, titik, garis bawah, atau tanda minus.';
        }
        if (trim((string) ($in['name'] ?? '')) === '') {
            $errors['name'] = 'Nama wajib diisi.';
        }
        $year = trim((string) ($in['academic_year'] ?? ''));
        if ($year !== '' && !preg_match('#^\d{4}/\d{4}$#', $year)) {
            $errors['academic_year'] = 'Format tahun ajaran: 2026/2027.';
        }
        return $errors;
    }

    /**
     * @param array{q?:string} $filter
     * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int}
     */
    public function paginate(array $filter, int $page, int $per = 50): array
    {
        $where = '';
        $params = [];
        if (($filter['q'] ?? '') !== '') {
            $where = 'WHERE c.code ILIKE ? OR c.name ILIKE ?';
            $like = '%' . addcslashes((string) $filter['q'], '%_\\') . '%';
            $params = [$like, $like];
        }
        $total = (int) $this->db->value("SELECT count(*) FROM courses c $where", $params);
        $pages = max(1, (int) ceil($total / $per));
        $page = min(max(1, $page), $pages);
        $items = $this->db->all(
            "SELECT c.*,
                    (SELECT count(*) FROM course_members m WHERE m.course_id = c.id AND m.role = 'student') AS students,
                    (SELECT string_agg(u.name, ', ' ORDER BY u.name) FROM course_members m JOIN users u ON u.id = m.user_id
                      WHERE m.course_id = c.id AND m.role = 'teacher') AS teachers
             FROM courses c $where ORDER BY c.academic_year DESC NULLS LAST, c.code LIMIT ? OFFSET ?",
            [...$params, $per, ($page - 1) * $per]
        );
        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Kelas yang diikuti pengguna beserta nama guru, dalam satu query (tanpa N+1).
     * @return list<array<string,mixed>>
     */
    public function forUser(int $userId): array
    {
        return $this->db->all(
            "SELECT c.id, c.code, c.name, c.academic_year, my.role AS my_role,
                    (SELECT string_agg(u.name, ', ' ORDER BY u.name) FROM course_members t JOIN users u ON u.id = t.user_id
                      WHERE t.course_id = c.id AND t.role = 'teacher') AS teachers
             FROM course_members my JOIN courses c ON c.id = my.course_id
             WHERE my.user_id = ? AND c.archived_at IS NULL
             ORDER BY c.name",
            [$userId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function members(int $courseId): array
    {
        return $this->db->all(
            'SELECT u.id, u.username, u.name, u.role AS account_role, m.role, m.source
             FROM course_members m JOIN users u ON u.id = m.user_id
             WHERE m.course_id = ? ORDER BY m.role DESC, u.name',
            [$courseId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function cohorts(int $courseId): array
    {
        return $this->db->all(
            'SELECT h.id, h.code, h.name, (SELECT count(*) FROM cohort_members x WHERE x.cohort_id = h.id) AS members
             FROM course_cohorts cc JOIN cohorts h ON h.id = cc.cohort_id WHERE cc.course_id = ? ORDER BY h.code',
            [$courseId]
        );
    }

    public function teacherCount(int $courseId): int
    {
        return (int) $this->db->value("SELECT count(*) FROM course_members WHERE course_id = ? AND role = 'teacher'", [$courseId]);
    }
}
