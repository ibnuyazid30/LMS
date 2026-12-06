<?php
declare(strict_types=1);

namespace Tests\Integration\Course;

use Tests\Support\HttpTestCase;

final class CourseAccessTest extends HttpTestCase
{
    private int $courseA;
    private int $courseB;
    private array $teacherA;
    private array $teacherB;
    private array $studentA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->courseA = $this->db->insert('courses', ['code' => 'MTK-A', 'name' => 'Matematika A']);
        $this->courseB = $this->db->insert('courses', ['code' => 'FIS-B', 'name' => 'Fisika B']);
        $this->teacherA = $this->createUser('teacher', ['name' => 'Bu Ani']);
        $this->teacherB = $this->createUser('teacher');
        $this->studentA = $this->createUser('student');
        $this->enrol($this->courseA, $this->teacherA, 'teacher');
        $this->enrol($this->courseB, $this->teacherB, 'teacher');
        $this->enrol($this->courseA, $this->studentA, 'student');
    }

    private function enrol(int $course, array $user, string $role): void
    {
        $this->db->exec('INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, ?)', [$course, $user['id'], $role]);
    }

    public function test_student_cannot_open_course_not_enrolled(): void
    {
        $this->actingAs($this->studentA);
        self::assertSame(403, $this->get("/kelas/{$this->courseB}")->getStatusCode());
        self::assertSame(200, $this->get("/kelas/{$this->courseA}")->getStatusCode());
    }

    public function test_teacher_of_other_course_cannot_manage_members(): void
    {
        $this->actingAs($this->teacherB);
        self::assertSame(403, $this->get("/kelas/{$this->courseA}/anggota")->getStatusCode());
        self::assertSame(403, $this->post("/kelas/{$this->courseA}/anggota", ['username' => $this->teacherB['username'], 'role' => 'teacher'])->getStatusCode());
        $this->actingAs($this->teacherA);
        self::assertSame(200, $this->get("/kelas/{$this->courseA}/anggota")->getStatusCode());
    }

    public function test_student_cannot_manage_members_of_own_course(): void
    {
        $this->actingAs($this->studentA);
        self::assertSame(403, $this->get("/kelas/{$this->courseA}/anggota")->getStatusCode());
    }

    public function test_admin_can_open_any_course(): void
    {
        $this->actingAs($this->createUser('admin'));
        self::assertSame(200, $this->get("/kelas/{$this->courseB}")->getStatusCode());
        self::assertSame(200, $this->get("/kelas/{$this->courseB}/anggota")->getStatusCode());
    }

    public function test_unknown_course_is_404(): void
    {
        $this->actingAs($this->createUser('admin'));
        self::assertSame(404, $this->get('/kelas/999999')->getStatusCode());
    }

    public function test_hidden_section_only_visible_to_teacher(): void
    {
        $this->db->insert('sections', ['course_id' => $this->courseA, 'title' => 'Bab Rahasia', 'visible' => false, 'position' => 1]);
        $this->db->insert('sections', ['course_id' => $this->courseA, 'title' => 'Bab Terbuka', 'position' => 0]);
        $this->actingAs($this->studentA);
        $body = $this->body($this->get("/kelas/{$this->courseA}"));
        self::assertStringContainsString('Bab Terbuka', $body);
        self::assertStringNotContainsString('Bab Rahasia', $body);
        $this->actingAs($this->teacherA);
        self::assertStringContainsString('Bab Rahasia', $this->body($this->get("/kelas/{$this->courseA}")));
    }

    public function test_dashboard_lists_only_my_courses_with_teacher_names(): void
    {
        $this->actingAs($this->studentA);
        $body = $this->body($this->get('/'));
        self::assertStringContainsString('Matematika A', $body);
        self::assertStringContainsString('Bu Ani', $body);
        self::assertStringNotContainsString('Fisika B', $body);
    }

    public function test_teacher_enrols_student_by_username_and_attaches_cohort(): void
    {
        $s = $this->createUser('student', ['username' => 'murid.baru']);
        $cohort = $this->db->insert('cohorts', ['code' => 'X-9', 'name' => 'X 9']);
        $member = $this->createUser('student');
        $this->db->exec('INSERT INTO cohort_members VALUES (?, ?)', [$cohort, $member['id']]);
        $this->actingAs($this->teacherA);

        self::assertSame(302, $this->post("/kelas/{$this->courseA}/anggota", ['username' => 'Murid.Baru', 'role' => 'student'])->getStatusCode());
        self::assertSame(302, $this->post("/kelas/{$this->courseA}/rombel", ['cohort_id' => (string) $cohort])->getStatusCode());
        $ids = array_map('intval', array_column($this->db->all('SELECT user_id FROM course_members WHERE course_id = ?', [$this->courseA]), 'user_id'));
        self::assertContains((int) $s['id'], $ids);
        self::assertContains((int) $member['id'], $ids);
    }

    public function test_enrol_unknown_username_shows_error(): void
    {
        $this->actingAs($this->teacherA);
        $this->post("/kelas/{$this->courseA}/anggota", ['username' => 'hantu', 'role' => 'student']);
        self::assertStringContainsString('tidak ditemukan', $this->session->get('_flash')[0]['message']);
    }

    public function test_unenrol_member(): void
    {
        $this->actingAs($this->teacherA);
        $r = $this->post("/kelas/{$this->courseA}/anggota/{$this->studentA['id']}/hapus");
        self::assertSame(302, $r->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM course_members WHERE course_id = ? AND user_id = ?', [$this->courseA, $this->studentA['id']]));
    }

    public function test_teacher_cannot_remove_self_as_last_teacher(): void
    {
        $this->actingAs($this->teacherA);
        $this->post("/kelas/{$this->courseA}/anggota/{$this->teacherA['id']}/hapus");
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM course_members WHERE course_id = ? AND role = 'teacher'", [$this->courseA]));
    }
}
