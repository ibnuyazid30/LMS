<?php
declare(strict_types=1);

namespace Tests\Integration\Seed;

use App\Domain\Course\EnrolmentService;
use App\Domain\User\PasswordHasher;
use App\Infra\Config;
use App\Seed\DemoSeeder;
use Tests\Support\DbTestCase;

final class DemoSeederTest extends DbTestCase
{
    private function seeder(): DemoSeeder
    {
        $hasher = new PasswordHasher(Config::fromArray(['ARGON_MEMORY_KIB' => '1024', 'ARGON_TIME' => '1']));
        return new DemoSeeder($this->db, $hasher, new EnrolmentService($this->db));
    }

    public function test_seeds_expected_counts_and_is_idempotent(): void
    {
        $this->seeder()->run(students: 100);
        $this->seeder()->run(students: 100);

        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM users WHERE role = 'admin'"));
        self::assertSame(5, (int) $this->db->value("SELECT count(*) FROM users WHERE role = 'teacher'"));
        self::assertSame(100, (int) $this->db->value("SELECT count(*) FROM users WHERE role = 'student'"));
        self::assertSame(20, (int) $this->db->value("SELECT count(*) FROM cohorts"));
        self::assertSame(20, (int) $this->db->value("SELECT count(*) FROM courses WHERE code <> 'UJIAN-BERSAMA'"));
        self::assertSame(5, (int) $this->db->value('SELECT count(*) FROM cohort_members WHERE cohort_id = (SELECT min(id) FROM cohorts)'));
        // setiap kelas mapel punya satu guru dan siswa satu rombel
        self::assertSame(0, (int) $this->db->value(
            "SELECT count(*) FROM courses c WHERE NOT EXISTS (SELECT 1 FROM course_members m WHERE m.course_id = c.id AND m.role = 'teacher')"
        ));
        $exam = (int) $this->db->value("SELECT id FROM courses WHERE code = 'UJIAN-BERSAMA'");
        self::assertSame(100, (int) $this->db->value("SELECT count(*) FROM course_members WHERE course_id = ? AND role = 'student'", [$exam]));
    }

    public function test_demo_accounts_can_log_in_with_documented_passwords(): void
    {
        $this->seeder()->run(students: 3);
        $hash = fn (string $u) => (string) $this->db->value('SELECT password_hash FROM users WHERE username = ?', [$u]);
        self::assertTrue(password_verify('admin12345', $hash('admin')));
        self::assertTrue(password_verify('guru12345', $hash('guru1')));
        self::assertTrue(password_verify('siswa123', $hash('siswa0003')));
        self::assertFalse($this->db->value("SELECT must_change_password FROM users WHERE username = 'siswa0001'"));
        self::assertTrue($this->db->value("SELECT must_change_password FROM users WHERE username = 'admin'"));
    }
}
