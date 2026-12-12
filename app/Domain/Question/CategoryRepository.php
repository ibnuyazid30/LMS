<?php
declare(strict_types=1);

namespace App\Domain\Question;

use App\Infra\Db;

/** Kategori bank soal per kelas. Setiap kelas punya satu kategori teratas ("Default untuk ..."). */
final class CategoryRepository
{
    public function __construct(private Db $db)
    {
    }

    public function ensureDefault(int $courseId): int
    {
        $id = $this->topId($courseId);
        if ($id !== null) {
            return $id;
        }
        $name = (string) $this->db->value('SELECT name FROM courses WHERE id = ?', [$courseId]);
        $this->db->exec(
            'INSERT INTO question_categories (course_id, parent_id, name) VALUES (?, NULL, ?)
             ON CONFLICT (course_id) WHERE parent_id IS NULL DO NOTHING',
            [$courseId, "Default untuk $name"]
        );
        return (int) $this->topId($courseId);
    }

    /** @return array<string,mixed>|null */
    public function findInCourse(int $courseId, int $id): ?array
    {
        return $this->db->one('SELECT * FROM question_categories WHERE id = ? AND course_id = ?', [$id, $courseId]);
    }

    /**
     * Pohon kategori dalam urutan pre-order (induk lalu anak, anak urut nama).
     * @return list<array<string,mixed>> tiap kategori + depth + count (jumlah soal langsung)
     */
    public function tree(int $courseId): array
    {
        $this->ensureDefault($courseId);
        $rows = $this->db->all(
            'SELECT c.*, (SELECT count(*) FROM questions q WHERE q.category_id = c.id) AS count
             FROM question_categories c WHERE c.course_id = ? ORDER BY c.sort, lower(c.name), c.id',
            [$courseId]
        );
        $children = [];
        foreach ($rows as $r) {
            $children[(int) ($r['parent_id'] ?? 0)][] = $r;
        }
        $out = [];
        $walk = function (int $parent, int $depth) use (&$walk, &$out, $children): void {
            foreach ($children[$parent] ?? [] as $c) {
                $c['depth'] = $depth;
                $c['count'] = (int) $c['count'];
                $out[] = $c;
                $walk((int) $c['id'], $depth + 1);
            }
        };
        $walk(0, 0);
        return $out;
    }

    public function create(int $courseId, ?int $parentId, string $name, string $info = ''): int
    {
        $name = $this->validName($name);
        $parentId ??= $this->ensureDefault($courseId);
        if (!$this->findInCourse($courseId, $parentId)) {
            throw new \DomainException('Kategori induk tidak valid.');
        }
        return $this->db->insert('question_categories', [
            'course_id' => $courseId, 'parent_id' => $parentId, 'name' => $name, 'info' => $info,
        ]);
    }

    public function update(int $id, string $name, string $info, ?int $parentId): void
    {
        $cat = $this->db->one('SELECT * FROM question_categories WHERE id = ?', [$id]) ?? throw new \DomainException('Kategori tidak ditemukan.');
        $row = ['name' => $this->validName($name), 'info' => $info];
        if ($cat['parent_id'] !== null && $parentId !== null && $parentId !== (int) $cat['parent_id']) {
            if (!$this->findInCourse((int) $cat['course_id'], $parentId)) {
                throw new \DomainException('Kategori induk tidak valid.');
            }
            if (in_array($parentId, $this->descendantIds($id), true)) {
                throw new \DomainException('Kategori tidak dapat dipindah ke dalam dirinya sendiri atau subkategorinya.');
            }
            $row['parent_id'] = $parentId;
        }
        $this->db->update('question_categories', $row, ['id' => $id]);
    }

    /** Hapus kategori; soal dan subkategorinya dipindah ke kategori induk. */
    public function delete(int $id): void
    {
        $cat = $this->db->one('SELECT * FROM question_categories WHERE id = ?', [$id]) ?? throw new \DomainException('Kategori tidak ditemukan.');
        if ($cat['parent_id'] === null) {
            throw new \DomainException('Kategori teratas tidak dapat dihapus.');
        }
        $this->db->tx(function () use ($id, $cat) {
            $this->db->exec('UPDATE questions SET category_id = ? WHERE category_id = ?', [$cat['parent_id'], $id]);
            $this->db->exec('UPDATE quiz_slots SET random_category_id = ? WHERE random_category_id = ?', [$cat['parent_id'], $id]);
            $this->db->exec('UPDATE question_categories SET parent_id = ? WHERE parent_id = ?', [$cat['parent_id'], $id]);
            $this->db->exec('DELETE FROM question_categories WHERE id = ?', [$id]);
        });
    }

    /** @param list<string> $segments nama kategori bertingkat di bawah $parentId */
    public function findOrCreatePath(int $courseId, int $parentId, array $segments): int
    {
        $current = $parentId;
        foreach ($segments as $seg) {
            $seg = mb_substr(trim($seg), 0, 255);
            if ($seg === '') {
                continue;
            }
            $id = $this->db->value(
                'SELECT id FROM question_categories WHERE course_id = ? AND parent_id = ? AND name = ? ORDER BY id LIMIT 1',
                [$courseId, $current, $seg]
            );
            $current = $id !== null ? (int) $id : $this->db->insert('question_categories', [
                'course_id' => $courseId, 'parent_id' => $current, 'name' => $seg,
            ]);
        }
        return $current;
    }

    /** @return list<int> id kategori beserta semua turunannya */
    public function descendantIds(int $id): array
    {
        return array_map('intval', array_column($this->db->all(
            'WITH RECURSIVE t AS (SELECT id FROM question_categories WHERE id = ?
                UNION ALL SELECT c.id FROM question_categories c JOIN t ON c.parent_id = t.id)
             SELECT id FROM t',
            [$id]
        ), 'id'));
    }

    private function topId(int $courseId): ?int
    {
        $id = $this->db->value('SELECT id FROM question_categories WHERE course_id = ? AND parent_id IS NULL', [$courseId]);
        return $id === null ? null : (int) $id;
    }

    private function validName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new \DomainException('Nama kategori wajib diisi.');
        }
        return mb_substr($name, 0, 255);
    }
}
