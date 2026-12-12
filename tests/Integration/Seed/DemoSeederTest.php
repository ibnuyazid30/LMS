<?php
declare(strict_types=1);

namespace Tests\Integration\Seed;

use App\Domain\Course\EnrolmentService;
use App\Domain\User\PasswordHasher;
use App\Infra\Config;
use App\Seed\DemoSeeder;
use App\Seed\QuizSeeder;
use Tests\Support\HttpTestCase;

final class DemoSeederTest extends HttpTestCase
{
    private function seeder(): DemoSeeder
    {
        $hasher = new PasswordHasher(Config::fromArray(['ARGON_MEMORY_KIB' => '1024', 'ARGON_TIME' => '1']));
        return new DemoSeeder($this->db, $hasher, new EnrolmentService($this->db), $this->app->getContainer()->get(QuizSeeder::class));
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

    public function test_seeds_quizzes_for_first_three_courses_idempotently(): void
    {
        $this->seeder()->run(students: 40);
        $count = fn () => [
            (int) $this->db->value('SELECT count(*) FROM quizzes'),
            (int) $this->db->value('SELECT count(*) FROM questions'),
            (int) $this->db->value('SELECT count(*) FROM quiz_slots'),
        ];
        self::assertSame([6, 36, 45], $count(), '3 kelas × (2 kuis, 12 soal, 5 + 10 slot)');
        $this->seeder()->run(students: 40);
        self::assertSame([6, 36, 45], $count(), 'seed kedua tidak menggandakan');

        $course = (int) $this->db->value("SELECT id FROM courses WHERE code = 'MTK-X-1'");
        $types = $this->db->all('SELECT DISTINCT v.qtype FROM questions q JOIN question_versions v ON v.id = q.current_version_id
            JOIN question_categories c ON c.id = q.category_id WHERE c.course_id = ? ORDER BY 1', [$course]);
        self::assertSame(['cloze', 'description', 'essay', 'matching', 'multichoice', 'numerical', 'shortanswer', 'truefalse'], array_column($types, 'qtype'));
        $quizzes = $this->db->all('SELECT id, title, time_limit_sec FROM quizzes WHERE course_id = ? ORDER BY id', [$course]);
        self::assertNull($quizzes[0]['time_limit_sec']);
        self::assertSame(3600, (int) $quizzes[1]['time_limit_sec']);
        self::assertSame(3, (int) $this->db->value('SELECT count(*) FROM quiz_slots WHERE quiz_id = ? AND random_category_id IS NOT NULL', [$quizzes[1]['id']]));
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM course_items WHERE course_id = ? AND quiz_id IS NOT NULL', [$course]));
        self::assertSame([1], array_map('intval', array_column($this->db->all('SELECT DISTINCT questions_per_page FROM quizzes'), 'questions_per_page')),
            'kuis contoh menampilkan satu soal per halaman');

        // kuis contoh bisa langsung dikerjakan siswa kelas tersebut
        $student = (int) $this->db->value("SELECT user_id FROM course_members WHERE course_id = ? AND role = 'student' LIMIT 1", [$course]);
        $aid = $this->app->getContainer()->get(\App\Domain\Quiz\AttemptService::class)->start((int) $quizzes[1]['id'], $student, '127.0.0.1', true);
        $layout = json_decode((string) $this->db->value('SELECT layout FROM quiz_attempts WHERE id = ?', [$aid]), true);
        self::assertCount(10, $layout);
        self::assertSame(range(0, 9), array_column($layout, 'page'), 'setiap soal di halamannya sendiri');
    }
}
