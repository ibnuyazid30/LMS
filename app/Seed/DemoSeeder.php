<?php
declare(strict_types=1);

namespace App\Seed;

use App\Domain\Course\EnrolmentService;
use App\Domain\User\PasswordHasher;
use App\Infra\Db;

/**
 * Data contoh: 1 admin, 5 guru, N siswa (default 1.700), 20 rombel, 20 kelas mapel,
 * dan satu kelas "UJIAN-BERSAMA" berisi semua siswa untuk skenario ujian serentak.
 * Tiga kelas pertama mendapat bank soal (12 soal) dan dua kuis contoh.
 * Idempoten: aman dijalankan berulang.
 */
final class DemoSeeder
{
    private const SUBJECTS = [
        'MTK' => 'Matematika', 'BIN' => 'Bahasa Indonesia', 'BIG' => 'Bahasa Inggris', 'FIS' => 'Fisika', 'BIO' => 'Biologi',
    ];

    public function __construct(
        private Db $db,
        private PasswordHasher $hasher,
        private EnrolmentService $enrolment,
        private QuizSeeder $quizzes,
    )
    {
    }

    /** @return array<string,int> ringkasan */
    public function run(int $students = 1700, int $teachers = 5, ?callable $log = null): array
    {
        $log ??= static fn (string $m) => null;
        $year = '2026/2027';

        // Hash dihitung sekali per jenis akun (argon2 sengaja lambat).
        $adminHash = $this->hasher->hash('admin12345');
        $teacherHash = $this->hasher->hash('guru12345');
        $studentHash = $this->hasher->hash('siswa123');

        $this->db->exec(
            "INSERT INTO users (username, name, role, password_hash, must_change_password)
             VALUES ('admin', 'Administrator', 'admin', ?, true) ON CONFLICT (username) DO NOTHING",
            [$adminHash]
        );
        $teacherIds = [];
        for ($t = 1; $t <= $teachers; $t++) {
            $this->db->exec(
                "INSERT INTO users (username, name, role, password_hash, must_change_password)
                 VALUES (?, ?, 'teacher', ?, false) ON CONFLICT (username) DO NOTHING",
                ["guru$t", "Guru Contoh $t", $teacherHash]
            );
            $teacherIds[] = (int) $this->db->value('SELECT id FROM users WHERE username = ?', ["guru$t"]);
        }
        $log("Admin & $teachers guru siap.");

        // Siswa dimasukkan per 500 baris dalam satu INSERT.
        for ($start = 1; $start <= $students; $start += 500) {
            $end = min($students, $start + 499);
            $values = [];
            $params = [];
            for ($i = $start; $i <= $end; $i++) {
                $values[] = "(?, ?, 'student', ?, false)";
                array_push($params, sprintf('siswa%04d', $i), sprintf('Siswa %04d', $i), $studentHash);
            }
            $this->db->exec(
                'INSERT INTO users (username, name, role, password_hash, must_change_password) VALUES '
                . implode(',', $values) . ' ON CONFLICT (username) DO NOTHING',
                $params
            );
        }
        $log("$students siswa siap.");

        // 20 rombel: X-1..X-7, XI-1..XI-7, XII-1..XII-6
        $cohortCodes = [];
        foreach (['X' => 7, 'XI' => 7, 'XII' => 6] as $grade => $n) {
            for ($k = 1; $k <= $n; $k++) {
                $cohortCodes[] = "$grade-$k";
            }
        }
        $cohortIds = [];
        foreach ($cohortCodes as $code) {
            $this->db->exec(
                'INSERT INTO cohorts (code, name, academic_year) VALUES (?, ?, ?) ON CONFLICT (code) DO NOTHING',
                [$code, str_replace('-', ' ', $code), $year]
            );
            $cohortIds[] = (int) $this->db->value('SELECT id FROM cohorts WHERE code = ?', [$code]);
        }
        // Siswa dibagi rata ke rombel (siswa ke-i → rombel i mod 20), dalam satu query.
        $this->db->exec(
            "INSERT INTO cohort_members (cohort_id, user_id)
             SELECT (?::bigint[])[1 + ((substring(u.username from 6)::int - 1) % ?)], u.id
             FROM users u WHERE u.role = 'student' AND u.username ~ '^siswa[0-9]{4}$'
             ON CONFLICT DO NOTHING",
            ['{' . implode(',', $cohortIds) . '}', count($cohortIds)]
        );
        $log('20 rombel siap.');

        // 20 kelas mapel, masing-masing untuk satu rombel dan satu guru.
        $subjects = array_keys(self::SUBJECTS);
        $quizCourses = [];
        foreach ($cohortCodes as $i => $cohortCode) {
            $subject = $subjects[$i % count($subjects)];
            $code = "$subject-$cohortCode";
            $courseId = $this->upsertCourse($code, self::SUBJECTS[$subject] . ' ' . str_replace('-', ' ', $cohortCode), $year);
            $this->enrolment->enrol($courseId, $teacherIds[$i % count($teacherIds)], 'teacher');
            $this->enrolment->attachCohort($courseId, $cohortIds[$i]);
            if ($i < 3) {
                $quizCourses[$courseId] = $teacherIds[$i % count($teacherIds)];
            }
        }
        // Kelas ujian bersama: semua rombel.
        $examId = $this->upsertCourse('UJIAN-BERSAMA', 'Ujian Bersama (semua siswa)', $year);
        $this->enrolment->enrol($examId, $teacherIds[0], 'teacher');
        foreach ($cohortIds as $cid) {
            $this->enrolment->attachCohort($examId, $cid);
        }
        $log('Kelas siap.');
        foreach ($quizCourses as $courseId => $teacherId) {
            $this->quizzes->seed($courseId, $teacherId);
        }
        $log('Kuis contoh siap (3 kelas pertama).');

        return [
            'students' => (int) $this->db->value("SELECT count(*) FROM users WHERE role = 'student'"),
            'teachers' => (int) $this->db->value("SELECT count(*) FROM users WHERE role = 'teacher'"),
            'courses' => (int) $this->db->value('SELECT count(*) FROM courses'),
            'cohorts' => (int) $this->db->value('SELECT count(*) FROM cohorts'),
            'quizzes' => (int) $this->db->value('SELECT count(*) FROM quizzes'),
        ];
    }

    private function upsertCourse(string $code, string $name, string $year): int
    {
        $this->db->exec(
            'INSERT INTO courses (code, name, academic_year, description) VALUES (?, ?, ?, ?) ON CONFLICT (code) DO NOTHING',
            [$code, $name, $year, 'Kelas contoh dari seeder.']
        );
        return (int) $this->db->value('SELECT id FROM courses WHERE code = ?', [$code]);
    }
}
