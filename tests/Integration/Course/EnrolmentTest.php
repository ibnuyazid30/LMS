<?php
declare(strict_types=1);

namespace Tests\Integration\Course;

use App\Domain\Course\EnrolmentService;
use Tests\Support\DbTestCase;

final class EnrolmentTest extends DbTestCase
{
    private EnrolmentService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new EnrolmentService($this->db);
    }

    private function user(string $role = 'student'): int
    {
        static $n = 0;
        $n++;
        return $this->db->insert('users', ['username' => "u{$n}_" . bin2hex(random_bytes(3)), 'name' => "U$n", 'password_hash' => 'x', 'role' => $role]);
    }

    private function course(string $code): int
    {
        return $this->db->insert('courses', ['code' => $code, 'name' => "Kelas $code"]);
    }

    private function cohort(string $code, array $members): int
    {
        $id = $this->db->insert('cohorts', ['code' => $code, 'name' => $code]);
        foreach ($members as $m) {
            $this->db->exec('INSERT INTO cohort_members (cohort_id, user_id) VALUES (?, ?)', [$id, $m]);
        }
        return $id;
    }

    /** @return array<int,array{role:string,source:string}> */
    private function members(int $courseId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT user_id, role, source FROM course_members WHERE course_id = ?', [$courseId]) as $r) {
            $out[$r['user_id']] = ['role' => $r['role'], 'source' => $r['source']];
        }
        return $out;
    }

    public function test_attach_cohort_enrols_all_members_as_students(): void
    {
        [$a, $b, $c] = [$this->user(), $this->user(), $this->user()];
        $course = $this->course('MTK-X1');
        $this->svc->attachCohort($course, $this->cohort('X-1', [$a, $b, $c]));
        $m = $this->members($course);
        self::assertCount(3, $m);
        self::assertSame(['role' => 'student', 'source' => 'cohort'], $m[$a]);
    }

    public function test_detach_cohort_keeps_manual_enrolments(): void
    {
        [$a, $b] = [$this->user(), $this->user()];
        $course = $this->course('MTK-X1');
        $cohort = $this->cohort('X-1', [$a, $b]);
        $this->svc->attachCohort($course, $cohort);
        $this->svc->enrol($course, $b, 'student', 'manual');
        $this->svc->detachCohort($course, $cohort);
        $m = $this->members($course);
        self::assertArrayNotHasKey($a, $m);
        self::assertSame(['role' => 'student', 'source' => 'manual'], $m[$b]);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM course_cohorts WHERE course_id = ?', [$course]));
    }

    public function test_detach_keeps_users_covered_by_another_attached_cohort(): void
    {
        $a = $this->user();
        $course = $this->course('BIO-X');
        $c1 = $this->cohort('X-1', [$a]);
        $c2 = $this->cohort('PEMINATAN', [$a]);
        $this->svc->attachCohort($course, $c1);
        $this->svc->attachCohort($course, $c2);
        $this->svc->detachCohort($course, $c1);
        self::assertArrayHasKey($a, $this->members($course));
    }

    public function test_new_cohort_member_is_enrolled_into_attached_courses(): void
    {
        $course1 = $this->course('A');
        $course2 = $this->course('B');
        $cohort = $this->cohort('X-2', []);
        $this->svc->attachCohort($course1, $cohort);
        $this->svc->attachCohort($course2, $cohort);
        $u = $this->user();
        $this->svc->addCohortMember($cohort, $u);
        self::assertArrayHasKey($u, $this->members($course1));
        self::assertArrayHasKey($u, $this->members($course2));
    }

    public function test_removed_cohort_member_loses_cohort_enrolment_only(): void
    {
        $course = $this->course('A');
        $u = $this->user();
        $cohort = $this->cohort('X-3', [$u]);
        $this->svc->attachCohort($course, $cohort);
        $this->svc->removeCohortMember($cohort, $u);
        self::assertArrayNotHasKey($u, $this->members($course));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM cohort_members WHERE user_id = ?', [$u]));
    }

    public function test_manual_enrol_overrides_cohort_source(): void
    {
        $course = $this->course('A');
        $u = $this->user();
        $this->svc->attachCohort($course, $this->cohort('X-4', [$u]));
        $this->svc->enrol($course, $u, 'student', 'manual');
        self::assertSame('manual', $this->members($course)[$u]['source']);
    }

    public function test_cohort_attach_does_not_downgrade_existing_teacher(): void
    {
        $course = $this->course('A');
        $t = $this->user('teacher');
        $this->svc->enrol($course, $t, 'teacher');
        $this->svc->attachCohort($course, $this->cohort('X-5', [$t]));
        self::assertSame('teacher', $this->members($course)[$t]['role']);
    }

    public function test_role_must_match_account_role(): void
    {
        $course = $this->course('A');
        $s = $this->user('student');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Siswa tidak dapat menjadi guru kelas');
        $this->svc->enrol($course, $s, 'teacher');
    }

    public function test_teacher_account_cannot_be_enrolled_as_student(): void
    {
        $course = $this->course('A');
        $t = $this->user('teacher');
        $this->expectException(\DomainException::class);
        $this->svc->enrol($course, $t, 'student');
    }
}
