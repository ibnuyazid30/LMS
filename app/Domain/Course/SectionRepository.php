<?php
declare(strict_types=1);

namespace App\Domain\Course;

use App\Infra\Db;

final class SectionRepository
{
    public function __construct(private Db $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function forCourse(int $courseId, bool $includeHidden): array
    {
        return $this->db->all(
            'SELECT * FROM sections WHERE course_id = ?' . ($includeHidden ? '' : ' AND visible') . ' ORDER BY position, id',
            [$courseId]
        );
    }

    /** @return array<string,mixed>|null hanya jika topik milik kelas tersebut */
    public function findInCourse(int $courseId, int $sectionId): ?array
    {
        return $this->db->one('SELECT * FROM sections WHERE id = ? AND course_id = ?', [$sectionId, $courseId]);
    }

    public function create(int $courseId, string $title, string $summary = ''): int
    {
        return $this->db->insert('sections', [
            'course_id' => $courseId,
            'title' => $title,
            'summary' => $summary,
            'position' => (int) $this->db->value('SELECT coalesce(max(position) + 1, 0) FROM sections WHERE course_id = ?', [$courseId]),
        ]);
    }

    public function update(int $sectionId, string $title, string $summary, bool $visible): void
    {
        $this->db->update('sections', ['title' => $title, 'summary' => $summary, 'visible' => $visible], ['id' => $sectionId]);
    }

    public function delete(int $sectionId): void
    {
        $this->db->exec('DELETE FROM sections WHERE id = ?', [$sectionId]);
    }

    /**
     * Simpan urutan baru. Semua id harus milik kelas tersebut.
     * @param list<int> $sectionIds
     */
    public function reorder(int $courseId, array $sectionIds): void
    {
        $sectionIds = array_values(array_unique(array_map('intval', $sectionIds)));
        if ($sectionIds === []) {
            return;
        }
        $owned = (int) $this->db->value(
            'SELECT count(*) FROM sections WHERE course_id = ? AND id IN (' . Db::placeholders(count($sectionIds)) . ')',
            [$courseId, ...$sectionIds]
        );
        if ($owned !== count($sectionIds)) {
            throw new \DomainException('Topik tidak valid untuk kelas ini.');
        }
        // Satu UPDATE untuk semua posisi.
        $this->db->exec(
            'UPDATE sections s SET position = v.pos - 1
             FROM unnest(?::bigint[]) WITH ORDINALITY AS v(id, pos)
             WHERE s.id = v.id AND s.course_id = ?',
            ['{' . implode(',', $sectionIds) . '}', $courseId]
        );
    }
}
