<?php
declare(strict_types=1);

namespace App\Domain\Question;

use App\Infra\Db;

/** Kueri baca bank soal. Semua akses dibatasi per kelas (course_id) untuk mencegah IDOR. */
final class QuestionRepository
{
    public const PER_PAGE = 50;

    public function __construct(private Db $db)
    {
    }

    /**
     * @param array{category_id:int,sub?:bool,q?:string} $filter
     * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int}
     */
    public function paginate(int $courseId, array $filter, int $page): array
    {
        $catIds = [(int) $filter['category_id']];
        if (!empty($filter['sub'])) {
            $catIds = (new CategoryRepository($this->db))->descendantIds($catIds[0]);
        }
        $where = 'c.course_id = ? AND q.category_id IN (' . Db::placeholders(count($catIds)) . ')';
        $params = [$courseId, ...$catIds];
        $search = trim((string) ($filter['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (v.name ILIKE ? OR v.questiontext ILIKE ?)';
            array_push($params, $like, $like);
        }
        $from = "FROM questions q
                 JOIN question_categories c ON c.id = q.category_id
                 JOIN question_versions v ON v.id = q.current_version_id
                 WHERE $where";
        $total = (int) $this->db->value("SELECT count(*) $from", $params);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $items = $this->db->all(
            "SELECT q.id, q.category_id, q.hidden, q.updated_at, v.name, v.qtype, v.version, v.defaultgrade,
                    c.name AS category_name, u.name AS creator
             FROM questions q
             JOIN question_categories c ON c.id = q.category_id
             JOIN question_versions v ON v.id = q.current_version_id
             LEFT JOIN users u ON u.id = q.created_by
             WHERE $where
             ORDER BY lower(v.name), q.id
             LIMIT ? OFFSET ?",
            [...$params, self::PER_PAGE, ($page - 1) * self::PER_PAGE]
        );
        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<string,mixed>|null baris soal (id, category_id, current_version_id, hidden) bila milik kelas ini */
    public function findInCourse(int $courseId, int $questionId): ?array
    {
        return $this->db->one(
            'SELECT q.id, q.category_id, q.current_version_id, q.hidden
             FROM questions q JOIN question_categories c ON c.id = q.category_id
             WHERE q.id = ? AND c.course_id = ?',
            [$questionId, $courseId]
        );
    }

    /** @return array{storage_key:string,mime:string}|null */
    public function fileFor(int $versionId, string $area, string $filename): ?array
    {
        return $this->db->one(
            'SELECT f.storage_key, f.mime FROM question_files qf JOIN files f ON f.id = qf.file_id
             WHERE qf.question_version_id = ? AND qf.filearea = ? AND qf.filename = ?',
            [$versionId, $area, $filename]
        );
    }

    /** @return list<int> id soal (urut) di kategori-kategori ini */
    public function idsInCategories(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }
        return array_map('intval', array_column($this->db->all(
            'SELECT id FROM questions WHERE category_id IN (' . Db::placeholders(count($categoryIds)) . ') ORDER BY category_id, id',
            array_values($categoryIds)
        ), 'id'));
    }
}
