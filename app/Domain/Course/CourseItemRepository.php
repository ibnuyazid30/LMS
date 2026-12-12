<?php
declare(strict_types=1);

namespace App\Domain\Course;

use App\Infra\Db;

/** Item (materi dan kuis) yang diurutkan di dalam topik. */
final class CourseItemRepository
{
    public function __construct(private Db $db)
    {
    }

    public function append(int $courseId, int $sectionId, string $kind, int $refId, bool $visible): int
    {
        return $this->db->insert('course_items', [
            'course_id' => $courseId,
            'section_id' => $sectionId,
            'kind' => $kind,
            $kind === 'material' ? 'material_id' : 'quiz_id' => $refId,
            'visible' => $visible,
            'position' => (int) $this->db->value('SELECT coalesce(max(position) + 1, 0) FROM course_items WHERE section_id = ?', [$sectionId]),
        ]);
    }

    /**
     * Item per topik untuk halaman kelas.
     * @return array<int, list<array<string,mixed>>> section_id => item
     */
    public function bySection(int $courseId, bool $includeHidden): array
    {
        $rows = $this->db->all(
            'SELECT ci.id, ci.section_id, ci.kind, ci.visible, ci.material_id, ci.quiz_id, coalesce(m.title, z.title) AS title,
                    m.kind AS material_kind, m.conversion_status, f.original_name, z.time_open, z.time_close
             FROM course_items ci
             LEFT JOIN materials m ON m.id = ci.material_id
             LEFT JOIN quizzes z ON z.id = ci.quiz_id
             LEFT JOIN files f ON f.id = m.file_id
             WHERE ci.course_id = ?' . ($includeHidden ? '' : ' AND ci.visible') . '
             ORDER BY ci.section_id, ci.position, ci.id',
            [$courseId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['section_id']][] = $r;
        }
        return $out;
    }

    /**
     * Simpan urutan item dalam satu topik (item boleh pindah dari topik lain di kelas yang sama).
     * @param list<int> $itemIds
     */
    public function reorder(int $courseId, int $sectionId, array $itemIds): void
    {
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
        $sectionOk = $this->db->value('SELECT 1 FROM sections WHERE id = ? AND course_id = ?', [$sectionId, $courseId]);
        if (!$sectionOk) {
            throw new \DomainException('Topik tidak valid untuk kelas ini.');
        }
        if ($itemIds === []) {
            return;
        }
        $owned = (int) $this->db->value(
            'SELECT count(*) FROM course_items WHERE course_id = ? AND id IN (' . Db::placeholders(count($itemIds)) . ')',
            [$courseId, ...$itemIds]
        );
        if ($owned !== count($itemIds)) {
            throw new \DomainException('Item tidak valid untuk kelas ini.');
        }
        $this->db->exec(
            'UPDATE course_items ci SET section_id = ?, position = v.pos - 1
             FROM unnest(?::bigint[]) WITH ORDINALITY AS v(id, pos)
             WHERE ci.id = v.id AND ci.course_id = ?',
            [$sectionId, '{' . implode(',', $itemIds) . '}', $courseId]
        );
    }
}
