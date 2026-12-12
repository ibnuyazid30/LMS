<?php
declare(strict_types=1);

namespace Tests\Integration\Material;

use Tests\Support\FileFixtures as F;
use Tests\Support\HttpTestCase;

final class ScormReportTest extends HttpTestCase
{
    private int $course;
    private int $section;
    private array $teacher;
    private array $a;
    private array $b;
    private int $mid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        $this->section = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'Bab 1', 'position' => 0]);
        $this->teacher = $this->createUser('teacher');
        $this->a = $this->createUser('student', ['name' => 'Andi Pratama']);
        $this->b = $this->createUser('student', ['name' => 'Budi Santoso']);
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher'), (?, ?, 'student'), (?, ?, 'student')",
            [$this->course, $this->teacher['id'], $this->course, $this->a['id'], $this->course, $this->b['id']]);
        $this->actingAs($this->teacher);
        $r = $this->request('POST', "/kelas/{$this->course}/topik/{$this->section}/materi/baru",
            ['kind' => 'scorm', 'title' => 'Simulasi Rangkaian Listrik', 'description' => '', 'visible' => '1'], [],
            ['file' => $this->uploaded(F::scorm(), 'paket.zip')]);
        self::assertSame(302, $r->getStatusCode());
        $this->mid = (int) $this->db->value('SELECT max(id) FROM materials');
        $this->db->exec("INSERT INTO scorm_tracks (material_id, user_id, status, score_raw, best_grade, total_time_sec) VALUES (?, ?, 'passed', 80, 80, 600)",
            [$this->mid, $this->a['id']]);
    }

    protected function tearDown(): void
    {
        F::cleanup();
        parent::tearDown();
    }

    public function test_report_lists_every_student_with_status_grade_time(): void
    {
        $this->actingAs($this->teacher);
        $r = $this->get("/kelas/{$this->course}/materi/{$this->mid}/laporan");
        self::assertSame(200, $r->getStatusCode());
        $page = $this->body($r);
        self::assertStringContainsString('Andi Pratama', $page);
        self::assertStringContainsString('Lulus', $page);
        self::assertStringContainsString('80,00', $page);
        self::assertStringContainsString('10 mnt', $page);
        self::assertStringContainsString('Budi Santoso', $page);
        self::assertStringContainsString('Belum dibuka', $page);
        self::assertLessThan(strpos($page, 'Budi Santoso'), strpos($page, 'Andi Pratama'));
    }

    public function test_report_time_shows_hours(): void
    {
        $this->db->exec('UPDATE scorm_tracks SET total_time_sec = 4500');
        $this->actingAs($this->teacher);
        self::assertStringContainsString('1 jam 15 mnt', $this->body($this->get("/kelas/{$this->course}/materi/{$this->mid}/laporan")));
    }

    public function test_material_page_has_report_button_for_teacher(): void
    {
        $this->actingAs($this->teacher);
        self::assertStringContainsString("/kelas/{$this->course}/materi/{$this->mid}/laporan",
            $this->body($this->get("/kelas/{$this->course}/materi/{$this->mid}")));
    }

    public function test_gradebook_has_scorm_column_and_export(): void
    {
        $this->actingAs($this->teacher);
        $page = $this->body($this->get("/kelas/{$this->course}/nilai"));
        self::assertStringContainsString('Simulasi Rangkaian Listrik', $page);
        self::assertStringContainsString('80,00', $page);
        self::assertStringNotContainsString('Belum ada kuis di kelas ini', $page);
        $csv = $this->body($this->get("/kelas/{$this->course}/nilai/ekspor?format=csv"));
        self::assertStringContainsString('Simulasi Rangkaian Listrik (maks 100)', $csv);
        self::assertStringContainsString('80.00', $csv);
    }

    public function test_student_grades_page_lists_scorm(): void
    {
        $this->actingAs($this->a);
        $page = $this->body($this->get("/kelas/{$this->course}/nilai"));
        self::assertStringContainsString('Aktivitas', $page);
        self::assertStringContainsString('Simulasi Rangkaian Listrik', $page);
        self::assertStringContainsString('80,00', $page);
        self::assertStringContainsString("/kelas/{$this->course}/materi/{$this->mid}", $page);
    }

    public function test_hidden_scorm_not_listed_for_student(): void
    {
        $this->db->exec('UPDATE course_items SET visible = false WHERE material_id = ?', [$this->mid]);
        $this->actingAs($this->a);
        self::assertStringNotContainsString('Simulasi Rangkaian Listrik', $this->body($this->get("/kelas/{$this->course}/nilai")));
    }

    public function test_student_cannot_open_report(): void
    {
        $this->actingAs($this->a);
        self::assertSame(403, $this->get("/kelas/{$this->course}/materi/{$this->mid}/laporan")->getStatusCode());
    }
}
