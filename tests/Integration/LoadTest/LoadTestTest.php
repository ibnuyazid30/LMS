<?php
declare(strict_types=1);

namespace Tests\Integration\LoadTest;

use App\Domain\Quiz\AttemptGrader;
use App\Domain\Quiz\AttemptService;
use App\LoadTest\AnswerKey;
use App\LoadTest\ExamFixture;
use App\LoadTest\Verifier;
use Tests\Support\HttpTestCase;

final class LoadTestTest extends HttpTestCase
{
    private int $course;
    /** @var list<array> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = $this->db->insert('courses', ['code' => 'UJIAN-BERSAMA', 'name' => 'Ujian Bersama']);
        $teacher = $this->createUser('teacher');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher')", [$this->course, $teacher['id']]);
        foreach (['siswa0001', 'siswa0002', 'siswa0003'] as $u) {
            $s = $this->createUser('student', ['username' => $u]);
            $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'student')", [$this->course, $s['id']]);
            $this->students[] = $s;
        }
    }

    private function fixture(): ExamFixture
    {
        return $this->app->getContainer()->get(ExamFixture::class);
    }

    /** Siswa mengerjakan: semua jawaban final, kecuali slot yang diberi perlakuan khusus. */
    private function work(int $quiz, array $student, ?int $draftSlot = null, ?int $skipSlot = null): int
    {
        $svc = $this->app->getContainer()->get(AttemptService::class);
        $aid = $svc->start($quiz, (int) $student['id'], '127.0.0.1', true);
        $layout = json_decode((string) $this->db->value('SELECT layout FROM quiz_attempts WHERE id = ?', [$aid]), true);
        $answers = [];
        foreach ($layout as $s) {
            if ($s['slot'] === $skipSlot) {
                continue;
            }
            $r = $s['slot'] === $draftSlot ? AnswerKey::draft($student['username'], $s) : AnswerKey::final($student['username'], $s);
            if ($r !== null) {
                $answers[] = ['slot' => $s['slot'], 'seq' => 10, 'response' => $r];
            }
        }
        $svc->save($aid, (int) $student['id'], $answers);
        $svc->submit($aid, (int) $student['id']);
        $this->app->getContainer()->get(AttemptGrader::class)->grade($aid);
        return $aid;
    }

    public function test_prepare_is_idempotent_and_builds_exam(): void
    {
        $a = $this->fixture()->prepare();
        $b = $this->fixture()->prepare();
        self::assertSame($a, $b);
        self::assertSame($this->course, $a['course_id']);
        self::assertSame(30, $a['questions']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM quizzes WHERE title = 'Ujian Beban (load test)'"));
        self::assertSame(30, (int) $this->db->value('SELECT count(*) FROM quiz_slots WHERE quiz_id = ?', [$a['quiz_id']]));
        $types = array_column($this->db->all(
            'SELECT v.qtype, count(*) AS n FROM quiz_slots s JOIN questions q ON q.id = s.question_id
             JOIN question_versions v ON v.id = q.current_version_id WHERE s.quiz_id = ? GROUP BY 1 ORDER BY 1', [$a['quiz_id']]), 'n', 'qtype');
        self::assertEquals(['essay' => 2, 'multichoice' => 18, 'numerical' => 2, 'shortanswer' => 4, 'truefalse' => 4], $types);

        $aid = $this->work($a['quiz_id'], $this->students[0]);
        $layout = json_decode((string) $this->db->value('SELECT layout FROM quiz_attempts WHERE id = ?', [$aid]), true);
        self::assertCount(30, $layout);
        self::assertSame(5, max(array_column($layout, 'page')), '6 halaman, 5 soal per halaman');

        $this->fixture()->prepare();
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM quiz_attempts WHERE quiz_id = ?', [$a['quiz_id']]), 'attempt lama dihapus');
    }

    public function test_verify_counts_missing_and_wrong_answers(): void
    {
        $quiz = $this->fixture()->prepare()['quiz_id'];
        $this->work($quiz, $this->students[0]);
        $this->work($quiz, $this->students[1], draftSlot: 4);
        $this->work($quiz, $this->students[2], skipSlot: 9);

        $r = $this->app->getContainer()->get(Verifier::class)->verify($quiz);
        self::assertSame(3, $r['attempts']);
        self::assertSame(3, $r['submitted']);
        self::assertSame(3, $r['graded'], 'semua sudah dinilai otomatis (esai menunggu guru tetap dihitung)');
        self::assertSame(0, $r['in_progress']);
        self::assertSame(90, $r['expected']);
        self::assertSame(1, $r['missing']);
        self::assertSame(1, $r['wrong']);
        self::assertCount(2, $r['examples']);
        self::assertStringContainsString('siswa0002 slot 4', implode("\n", $r['examples']));
    }

    public function test_verify_clean_run(): void
    {
        $quiz = $this->fixture()->prepare()['quiz_id'];
        $this->work($quiz, $this->students[0]);
        $r = $this->app->getContainer()->get(Verifier::class)->verify($quiz);
        self::assertSame([1, 0, 0, 0], [$r['attempts'], $r['missing'], $r['wrong'], $r['in_progress']]);
        self::assertTrue(Verifier::passed($r));
    }
}
