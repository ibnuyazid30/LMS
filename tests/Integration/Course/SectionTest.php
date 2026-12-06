<?php
declare(strict_types=1);

namespace Tests\Integration\Course;

use Tests\Support\HttpTestCase;

final class SectionTest extends HttpTestCase
{
    private int $course;
    private array $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        $this->teacher = $this->createUser('teacher');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher')", [$this->course, $this->teacher['id']]);
        $this->actingAs($this->teacher);
    }

    public function test_teacher_creates_section_at_end(): void
    {
        $this->post("/kelas/{$this->course}/topik", ['title' => 'Pertemuan 1']);
        $this->post("/kelas/{$this->course}/topik", ['title' => 'Pertemuan 2', 'summary' => 'Ringkas']);
        $rows = $this->db->all('SELECT title, position FROM sections WHERE course_id = ? ORDER BY position', [$this->course]);
        self::assertSame([['title' => 'Pertemuan 1', 'position' => 0], ['title' => 'Pertemuan 2', 'position' => 1]], $rows);
    }

    public function test_empty_title_rejected(): void
    {
        $this->post("/kelas/{$this->course}/topik", ['title' => '  ']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM sections WHERE course_id = ?', [$this->course]));
    }

    public function test_reorder_saves_positions(): void
    {
        $a = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'A', 'position' => 0]);
        $b = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'B', 'position' => 1]);
        $c = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'C', 'position' => 2]);
        $r = $this->post("/kelas/{$this->course}/topik/urutan", ['ids' => [(string) $c, (string) $a, (string) $b]]);
        self::assertSame(204, $r->getStatusCode());
        $order = array_column($this->db->all('SELECT title FROM sections WHERE course_id = ? ORDER BY position', [$this->course]), 'title');
        self::assertSame(['C', 'A', 'B'], $order);
    }

    public function test_reorder_rejects_section_from_other_course(): void
    {
        $other = $this->db->insert('courses', ['code' => 'LAIN', 'name' => 'Lain']);
        $foreign = $this->db->insert('sections', ['course_id' => $other, 'title' => 'X', 'position' => 5]);
        $own = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'A', 'position' => 0]);
        $r = $this->post("/kelas/{$this->course}/topik/urutan", ['ids' => [(string) $foreign, (string) $own]]);
        self::assertSame(422, $r->getStatusCode());
        self::assertSame(5, (int) $this->db->value('SELECT position FROM sections WHERE id = ?', [$foreign]));
    }

    public function test_update_and_delete_section(): void
    {
        $s = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'Lama', 'position' => 0]);
        $this->post("/kelas/{$this->course}/topik/$s", ['title' => 'Baru', 'summary' => 'x']);
        $row = $this->db->one('SELECT title, visible FROM sections WHERE id = ?', [$s]);
        self::assertSame(['title' => 'Baru', 'visible' => false], $row);
        $this->post("/kelas/{$this->course}/topik/$s/hapus");
        self::assertNull($this->db->one('SELECT id FROM sections WHERE id = ?', [$s]));
    }

    public function test_cannot_edit_section_through_other_course_url(): void
    {
        $other = $this->db->insert('courses', ['code' => 'LAIN', 'name' => 'Lain']);
        $foreign = $this->db->insert('sections', ['course_id' => $other, 'title' => 'Milik lain', 'position' => 0]);
        self::assertSame(404, $this->post("/kelas/{$this->course}/topik/$foreign", ['title' => 'hack'])->getStatusCode());
    }

    public function test_student_cannot_create_section(): void
    {
        $s = $this->createUser('student');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'student')", [$this->course, $s['id']]);
        $this->actingAs($s);
        self::assertSame(403, $this->post("/kelas/{$this->course}/topik", ['title' => 'X'])->getStatusCode());
    }
}
