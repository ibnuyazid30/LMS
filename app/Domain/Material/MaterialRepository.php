<?php
declare(strict_types=1);

namespace App\Domain\Material;

use App\Infra\Db;

final class MaterialRepository
{
    private const SELECT = 'SELECT m.*, ci.id AS item_id, ci.section_id, ci.visible, s.visible AS section_visible,
            f.storage_key, f.mime, f.original_name, f.size,
            p.storage_key AS preview_key
        FROM materials m
        JOIN course_items ci ON ci.material_id = m.id
        JOIN sections s ON s.id = ci.section_id
        LEFT JOIN files f ON f.id = m.file_id
        LEFT JOIN files p ON p.id = m.preview_file_id';

    public function __construct(private Db $db)
    {
    }

    /**
     * Materi milik kelas tersebut. Untuk siswa ($includeHidden=false) materi atau topik
     * yang disembunyikan dianggap tidak ada.
     * @return array<string,mixed>|null
     */
    public function findInCourse(int $courseId, int $materialId, bool $includeHidden): ?array
    {
        return $this->db->one(
            self::SELECT . ' WHERE m.id = ? AND m.course_id = ?' . ($includeHidden ? '' : ' AND ci.visible AND s.visible'),
            [$materialId, $courseId]
        );
    }

    /** @return array<string,mixed>|null */
    public function find(int $materialId): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE m.id = ?', [$materialId]);
    }
}
