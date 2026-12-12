<?php
declare(strict_types=1);

namespace App\Domain\Grade;

use App\Infra\Db;

/** Kolom nilai manual (tugas offline, praktik, ujian kertas) dan nilainya per siswa. */
final class ManualGrades
{
    public const MAX_TITLE = 200;
    public const MAX_GRADE = 1000.0;

    public function __construct(private Db $db, private GradeSettings $settings)
    {
    }

    /** @return list<array{id:int,title:string,max_grade:float}> */
    public function items(int $courseId): array
    {
        return array_map(static fn ($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'max_grade' => (float) $r['max_grade']],
            $this->db->all('SELECT id, title, max_grade FROM manual_grade_items WHERE course_id = ? ORDER BY position, id', [$courseId]));
    }

    /** @return array{id:int,title:string,max_grade:float,course_id:int}|null */
    public function find(int $courseId, int $itemId): ?array
    {
        $r = $this->db->one('SELECT id, course_id, title, max_grade FROM manual_grade_items WHERE id = ? AND course_id = ?', [$itemId, $courseId]);
        return $r === null ? null : ['id' => (int) $r['id'], 'course_id' => (int) $r['course_id'], 'title' => (string) $r['title'], 'max_grade' => (float) $r['max_grade']];
    }

    public function create(int $courseId, string $title, float $max): int
    {
        self::check($title, $max);
        return $this->db->insert('manual_grade_items', [
            'course_id' => $courseId, 'title' => $title, 'max_grade' => $max,
            'position' => (int) $this->db->value('SELECT coalesce(max(position), -1) + 1 FROM manual_grade_items WHERE course_id = ?', [$courseId]),
        ]);
    }

    /** @throws \DomainException judul/maks tidak valid, atau ada nilai tersimpan di atas maks baru (disebut nama siswanya) */
    public function update(int $itemId, string $title, float $max): void
    {
        self::check($title, $max);
        $over = array_column($this->db->all(
            'SELECT u.name FROM manual_grades g JOIN users u ON u.id = g.user_id WHERE g.item_id = ? AND g.grade > ? ORDER BY lower(u.name)',
            [$itemId, $max]
        ), 'name');
        if ($over !== []) {
            throw new \DomainException('Nilai maksimal tidak bisa lebih kecil dari nilai yang sudah ada: ' . implode(', ', $over) . '.');
        }
        $this->db->exec('UPDATE manual_grade_items SET title = ?, max_grade = ? WHERE id = ?', [$title, $max, $itemId]);
    }

    public function delete(int $courseId, int $itemId): void
    {
        $this->db->tx(function () use ($courseId, $itemId) {
            $this->db->exec('DELETE FROM manual_grade_items WHERE id = ? AND course_id = ?', [$itemId, $courseId]);
            $this->settings->forget($courseId, 'manual', $itemId);
        });
    }

    /** @return array<int,float> userId => nilai */
    public function grades(int $itemId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT user_id, grade FROM manual_grades WHERE item_id = ?', [$itemId]) as $r) {
            $out[(int) $r['user_id']] = (float) $r['grade'];
        }
        return $out;
    }

    /** @return list<array{id:int,name:string,username:string}> siswa kelas, urut nama */
    public function students(int $courseId): array
    {
        return array_map(static fn ($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'username' => (string) $r['username']],
            $this->db->all("SELECT u.id, u.name, u.username FROM course_members m JOIN users u ON u.id = m.user_id
                WHERE m.course_id = ? AND m.role = 'student' ORDER BY lower(u.name), u.username, u.id", [$courseId]));
    }

    /**
     * Simpan nilai sekaligus (semua atau tidak sama sekali). null = hapus nilai siswa itu.
     * User yang bukan siswa kelas diabaikan.
     * @param array<int,?float> $grades userId => nilai
     * @return int jumlah nilai yang disimpan/dihapus
     * @throws \DomainException nilai di luar 0..maks
     */
    public function save(array $item, array $grades, int $by): int
    {
        $students = array_column($this->students((int) $item['course_id']), 'name', 'id');
        $bad = [];
        foreach ($grades as $uid => $g) {
            if (isset($students[$uid]) && $g !== null && ($g < 0 || $g > $item['max_grade'])) {
                $bad[] = $students[$uid];
            }
        }
        if ($bad !== []) {
            throw new \DomainException(sprintf('Nilai harus 0–%s. Periksa: %s.', Number::short($item['max_grade']), implode(', ', $bad)));
        }
        return $this->db->tx(function () use ($item, $grades, $students, $by) {
            $n = 0;
            foreach ($grades as $uid => $g) {
                if (!isset($students[$uid])) {
                    continue;
                }
                if ($g === null) {
                    $this->db->exec('DELETE FROM manual_grades WHERE item_id = ? AND user_id = ?', [$item['id'], $uid]);
                } else {
                    $this->db->exec(
                        'INSERT INTO manual_grades (item_id, user_id, grade, updated_by) VALUES (?, ?, ?, ?)
                         ON CONFLICT (item_id, user_id) DO UPDATE SET grade = EXCLUDED.grade, updated_by = EXCLUDED.updated_by, updated_at = now()',
                        [$item['id'], $uid, $g, $by]
                    );
                }
                $n++;
            }
            return $n;
        });
    }

    private static function check(string $title, float $max): void
    {
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            throw new \DomainException('Judul kolom wajib diisi (maksimal 200 karakter).');
        }
        if ($max <= 0 || $max > self::MAX_GRADE) {
            throw new \DomainException('Nilai maksimal harus lebih dari 0 dan paling besar 1000.');
        }
    }
}
