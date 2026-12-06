<?php
declare(strict_types=1);

namespace Tests\Integration\Admin;

use Tests\Support\HttpTestCase;

final class CourseCohortAdminTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->createUser('admin'));
    }

    public function test_create_course_normalizes_code(): void
    {
        $r = $this->post('/admin/kelas/baru', ['code' => 'mtk-x-1', 'name' => 'Matematika X-1', 'academic_year' => '2026/2027', 'description' => '']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('Matematika X-1', $this->db->value("SELECT name FROM courses WHERE code = 'MTK-X-1'"));
    }

    public function test_duplicate_course_code_rejected(): void
    {
        $this->db->insert('courses', ['code' => 'MTK', 'name' => 'A']);
        $r = $this->post('/admin/kelas/baru', ['code' => 'mtk', 'name' => 'B']);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('Kode kelas sudah dipakai', $this->body($r));
    }

    public function test_invalid_academic_year_rejected(): void
    {
        $r = $this->post('/admin/kelas/baru', ['code' => 'X', 'name' => 'B', 'academic_year' => '2026']);
        self::assertSame(422, $r->getStatusCode());
    }

    public function test_delete_course_writes_audit(): void
    {
        $id = $this->db->insert('courses', ['code' => 'HAPUS', 'name' => 'Akan dihapus']);
        $r = $this->post("/admin/kelas/$id/hapus");
        self::assertSame(302, $r->getStatusCode());
        self::assertNull($this->db->one('SELECT id FROM courses WHERE id = ?', [$id]));
        $audit = $this->db->one("SELECT data FROM audit_logs WHERE action = 'course.delete' AND entity_id = ?", [$id]);
        self::assertStringContainsString('HAPUS', $audit['data']);
    }

    public function test_delete_course_removes_question_files(): void
    {
        $id = $this->db->insert('courses', ['code' => 'SOAL', 'name' => 'Ada soal']);
        $c = $this->app->getContainer();
        $top = $c->get(\App\Domain\Question\CategoryRepository::class)->ensureDefault($id);
        $q = \App\Domain\Question\QuestionTypes::get('description')->defaults();
        $q['name'] = 'Info';
        $q['questiontext'] = '<p>x</p>';
        $q['files'] = [['area' => 'questiontext', 'name' => 'a.txt', 'content' => 'halo']];
        $c->get(\App\Domain\Question\QuestionService::class)->create($top, $q, (int) $this->createUser('teacher')['id']);
        $key = $this->db->value('SELECT storage_key FROM files');

        $this->post("/admin/kelas/$id/hapus");

        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM files'));
        self::assertFalse($this->storage->exists($key));
    }

    public function test_course_list_searchable(): void
    {
        $this->db->insert('courses', ['code' => 'BIO-1', 'name' => 'Biologi']);
        $this->db->insert('courses', ['code' => 'KIM-1', 'name' => 'Kimia']);
        $body = $this->body($this->get('/admin/kelas?q=bio'));
        self::assertStringContainsString('Biologi', $body);
        self::assertStringNotContainsString('Kimia', $body);
    }

    public function test_cohort_create_and_add_members_by_username_list(): void
    {
        $this->post('/admin/rombel/baru', ['code' => 'x-ipa-1', 'name' => 'X IPA 1', 'academic_year' => '2026/2027']);
        $cohort = (int) $this->db->value("SELECT id FROM cohorts WHERE code = 'X-IPA-1'");
        self::assertGreaterThan(0, $cohort);
        $a = $this->createUser('student', ['username' => 'sa']);
        $b = $this->createUser('student', ['username' => 'sb']);
        $course = $this->db->insert('courses', ['code' => 'C', 'name' => 'C']);
        $this->db->exec('INSERT INTO course_cohorts VALUES (?, ?)', [$course, $cohort]);
        $this->post("/admin/rombel/$cohort/anggota", ['usernames' => "sa\nSB\r\ntidakada\n\n"]);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM cohort_members WHERE cohort_id = ?', [$cohort]));
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM course_members WHERE course_id = ?', [$course]), 'anggota baru ikut ter-enrol');
        $flashes = implode(' ', array_column($this->session->get('_flash'), 'message'));
        self::assertStringContainsString('tidakada', $flashes);

        $this->post("/admin/rombel/$cohort/anggota/{$a['id']}/hapus");
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM cohort_members WHERE cohort_id = ?', [$cohort]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM course_members WHERE course_id = ?', [$course]));
    }

    public function test_teacher_cannot_access_admin_course_pages(): void
    {
        $this->actingAs($this->createUser('teacher'));
        self::assertSame(403, $this->get('/admin/kelas')->getStatusCode());
        self::assertSame(403, $this->get('/admin/rombel')->getStatusCode());
    }
}
