<?php
declare(strict_types=1);

namespace Tests\Integration\Question;

use App\Domain\Question\CategoryRepository;
use Tests\Support\DbTestCase;

final class CategoryRepositoryTest extends DbTestCase
{
    private CategoryRepository $repo;
    private int $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new CategoryRepository($this->db);
        $this->course = $this->db->insert('courses', ['code' => 'MTK', 'name' => 'Matematika']);
    }

    private function addQuestion(int $categoryId): void
    {
        $this->db->insert('questions', ['category_id' => $categoryId]);
    }

    public function test_default_category_created_once(): void
    {
        $a = $this->repo->ensureDefault($this->course);
        self::assertSame($a, $this->repo->ensureDefault($this->course));
        self::assertSame('Default untuk Matematika', $this->repo->findInCourse($this->course, $a)['name']);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM question_categories'));
    }

    public function test_tree_is_preorder_with_depth_and_counts(): void
    {
        $top = $this->repo->ensureDefault($this->course);
        $b = $this->repo->create($this->course, $top, 'B');
        $a = $this->repo->create($this->course, $top, 'A');
        $a1 = $this->repo->create($this->course, $a, 'A1');
        $this->addQuestion($a1);
        $this->addQuestion($a1);
        $tree = $this->repo->tree($this->course);
        self::assertSame([[$top, 0], [$a, 1], [$a1, 2], [$b, 1]], array_map(fn ($c) => [(int) $c['id'], $c['depth']], $tree));
        self::assertSame(2, $tree[2]['count']);
    }

    public function test_cannot_move_into_own_descendant(): void
    {
        $top = $this->repo->ensureDefault($this->course);
        $a = $this->repo->create($this->course, $top, 'A');
        $a1 = $this->repo->create($this->course, $a, 'A1');
        $this->expectException(\DomainException::class);
        $this->repo->update($a, 'A', '', $a1);
    }

    public function test_parent_must_belong_to_same_course(): void
    {
        $other = $this->db->insert('courses', ['code' => 'LAIN', 'name' => 'Lain']);
        $foreign = $this->repo->ensureDefault($other);
        $this->expectException(\DomainException::class);
        $this->repo->create($this->course, $foreign, 'X');
    }

    public function test_delete_moves_content_to_parent_and_last_top_is_protected(): void
    {
        $top = $this->repo->ensureDefault($this->course);
        $a = $this->repo->create($this->course, $top, 'A');
        $a1 = $this->repo->create($this->course, $a, 'A1');
        $this->addQuestion($a);
        $this->repo->delete($a);
        self::assertSame($top, (int) $this->db->value('SELECT parent_id FROM question_categories WHERE id = ?', [$a1]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM questions WHERE category_id = ?', [$top]));
        $this->expectException(\DomainException::class);
        $this->repo->delete($top);
    }

    public function test_find_or_create_path_is_idempotent(): void
    {
        $top = $this->repo->ensureDefault($this->course);
        $x = $this->repo->findOrCreatePath($this->course, $top, ['Bab 1', 'Sub/A']);
        self::assertSame($x, $this->repo->findOrCreatePath($this->course, $top, ['Bab 1', 'Sub/A']));
        self::assertSame($top, $this->repo->findOrCreatePath($this->course, $top, []));
        self::assertSame(3, (int) $this->db->value('SELECT count(*) FROM question_categories'));
        self::assertSame([$x], $this->repo->descendantIds($x));
        self::assertCount(3, $this->repo->descendantIds($top));
    }
}
