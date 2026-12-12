<?php
declare(strict_types=1);

namespace Tests\Integration\Quiz;

use App\Domain\Question\CategoryRepository;
use App\Domain\Quiz\AttemptGrader;
use App\Domain\Quiz\AttemptService;
use App\Domain\Quiz\SlotService;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

final class QuizAdminHttpTest extends HttpTestCase
{
    use QuizFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse();
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'title' => 'Ulangan Bab 1', 'intro' => '<p>Selamat mengerjakan</p>', 'time_open' => '', 'time_close' => '', 'time_limit_min' => '45',
            'attempts_allowed' => '2', 'grade_method' => 'highest', 'shuffle_questions' => '1', 'shuffle_answers' => '1', 'questions_per_page' => '5',
            'max_grade' => '100', 'password' => 'rahasia', 'ip_subnets' => '', 'tab_policy' => 'warn', 'tab_limit' => '3', 'visible' => '1',
            'review' => ['after_submit' => ['marks' => '1'], 'after_close' => ['responses' => '1', 'marks' => '1', 'correct' => '1', 'feedback' => '1']],
        ], $over);
    }

    private function createQuiz(array $over = []): int
    {
        $this->actingAs($this->teacher);
        $r = $this->post("/kelas/{$this->course}/topik/{$this->section}/kuis/baru", $this->form($over));
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        return (int) $this->db->value('SELECT max(id) FROM quizzes');
    }

    /** Siswa mengerjakan & mengirim (soal 1 PG benar, soal 2 esai). */
    private function submitted(int $quiz, ?array $student = null, string $essay = 'Jawaban esai'): int
    {
        $student ??= $this->student;
        $svc = $this->svc(AttemptService::class);
        $aid = $svc->start($quiz, (int) $student['id'], '10.0.0.1', true);
        $svc->submit($aid, (int) $student['id'], [['slot' => 1, 'seq' => 1, 'response' => ['answer' => '0']], ['slot' => 2, 'seq' => 1, 'response' => ['answer' => $essay]]]);
        $this->svc(AttemptGrader::class)->grade($aid);
        return $aid;
    }

    private function quizWithQuestions(): int
    {
        $quiz = $this->quiz(['title' => 'Kuis Esai']);
        $this->svc(SlotService::class)->addQuestions($quiz, [$this->mcQuestion(), $this->essayQuestion(null, 'Esai Siklus')]);
        return $quiz;
    }

    public function test_create_quiz_with_all_settings(): void
    {
        $this->actingAs($this->teacher);
        self::assertSame(200, $this->get("/kelas/{$this->course}/topik/{$this->section}/kuis/baru")->getStatusCode());
        $id = $this->createQuiz();
        $q = $this->db->one('SELECT * FROM quizzes WHERE id = ?', [$id]);
        self::assertSame('Ulangan Bab 1', $q['title']);
        self::assertSame(2700, (int) $q['time_limit_sec']);
        self::assertSame(5, (int) $q['questions_per_page']);
        self::assertStringStartsWith('$argon2id$', $q['password_hash']);
        self::assertTrue(json_decode($q['review_options'], true)['after_close']['feedback']);
        self::assertStringContainsString('Ulangan Bab 1', $this->body($this->get("/kelas/{$this->course}")));
        self::assertSame('quiz.create', $this->db->value('SELECT action FROM audit_logs WHERE entity_id = ? ORDER BY id DESC LIMIT 1', [$id]));
    }

    public function test_invalid_form_is_422(): void
    {
        $this->actingAs($this->teacher);
        $r = $this->post("/kelas/{$this->course}/topik/{$this->section}/kuis/baru", $this->form(['title' => '', 'max_grade' => '0']));
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('Judul kuis wajib diisi.', $this->body($r));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM quizzes'));
    }

    public function test_update_keeps_password_when_blank(): void
    {
        $id = $this->createQuiz();
        $hash = $this->db->value('SELECT password_hash FROM quizzes WHERE id = ?', [$id]);
        self::assertStringContainsString('Ulangan Bab 1', $this->body($this->get("/kelas/{$this->course}/kuis/$id/ubah")));
        $r = $this->post("/kelas/{$this->course}/kuis/$id/ubah", $this->form(['title' => 'Ulangan Revisi', 'password' => '']));
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $q = $this->db->one('SELECT * FROM quizzes WHERE id = ?', [$id]);
        self::assertSame('Ulangan Revisi', $q['title']);
        self::assertSame(2, (int) $q['version']);
        self::assertSame($hash, $q['password_hash']);
    }

    public function test_delete_quiz(): void
    {
        $id = $this->createQuiz();
        self::assertSame(302, $this->post("/kelas/{$this->course}/kuis/$id/hapus")->getStatusCode());
        self::assertNull($this->db->one('SELECT id FROM quizzes WHERE id = ?', [$id]));
        self::assertNotNull($this->db->one("SELECT id FROM audit_logs WHERE action = 'quiz.delete' AND entity_id = ?", [$id]));
    }

    public function test_slot_management(): void
    {
        $quiz = $this->createQuiz();
        $a = $this->mcQuestion(null, 'Soal Alfa');
        $b = $this->mcQuestion(null, 'Soal Beta');
        $cat = $this->svc(CategoryRepository::class)->create($this->course, $this->top, 'Kategori Acak');
        $base = "/kelas/{$this->course}/kuis/$quiz/soal";
        $html = $this->body($this->get($base));
        self::assertStringContainsString('Soal Alfa', $html, 'pemilih soal menampilkan bank');
        $this->post("$base/tambah", ['ids' => [$a, $b]]);
        $this->post("$base/acak", ['category_id' => $cat, 'sub' => '1', 'count' => '2', 'maxmark' => '2']);
        $slots = $this->db->all('SELECT id, question_id, random_category_id FROM quiz_slots WHERE quiz_id = ? ORDER BY position', [$quiz]);
        self::assertCount(4, $slots);
        $ids = array_column($slots, 'id');
        $r = $this->post("$base/urutan", ['ids' => [$ids[1], $ids[0], $ids[2], $ids[3]]], ['X-CSRF-Token' => $this->csrfToken(), 'Accept' => 'application/json']);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($b, (int) $this->db->value('SELECT question_id FROM quiz_slots WHERE quiz_id = ? ORDER BY position LIMIT 1', [$quiz]));
        $this->post("$base/{$ids[0]}/nilai", ['maxmark' => '3,5']);
        self::assertSame(3.5, (float) $this->db->value('SELECT maxmark FROM quiz_slots WHERE id = ?', [$ids[0]]));
        $this->post("$base/{$ids[3]}/hapus");
        self::assertSame(3, (int) $this->db->value('SELECT count(*) FROM quiz_slots WHERE quiz_id = ?', [$quiz]));
        self::assertStringContainsString('Kategori Acak', $this->body($this->get($base)));
    }

    public function test_slots_locked_after_attempt(): void
    {
        $quiz = $this->quizWithQuestions();
        $this->submitted($quiz);
        $this->actingAs($this->teacher);
        $base = "/kelas/{$this->course}/kuis/$quiz/soal";
        $this->post("$base/tambah", ['ids' => [$this->mcQuestion(null, 'Baru')]]);
        self::assertStringContainsString('sudah dikerjakan siswa', $this->body($this->get($base)));
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM quiz_slots WHERE quiz_id = ?', [$quiz]));
    }

    public function test_results_and_delete_attempt(): void
    {
        $quiz = $this->quizWithQuestions();
        $aid = $this->submitted($quiz);
        $this->db->exec('UPDATE quiz_attempts SET tab_violations = 4 WHERE id = ?', [$aid]);
        $this->svc(AttemptGrader::class)->setManualMark($aid, 2, 1, '', (int) $this->teacher['id']);
        self::assertNotNull($this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ?', [$quiz]));
        $this->actingAs($this->teacher);
        $html = $this->body($this->get("/kelas/{$this->course}/kuis/$quiz/hasil"));
        self::assertStringContainsString($this->student['name'], $html);
        self::assertStringContainsString('100,00', $html);
        self::assertMatchesRegularExpression('#<td[^>]*>\s*4\s*</td>#', $html, 'jumlah pindah tab');
        self::assertSame(302, $this->post("/kelas/{$this->course}/kuis/$quiz/attempt/$aid/hapus")->getStatusCode());
        self::assertNull($this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ?', [$quiz]));
        self::assertNotNull($this->db->one("SELECT id FROM audit_logs WHERE action = 'attempt.delete' AND entity_id = ?", [$aid]));
    }

    public function test_manual_grading_many_attempts(): void
    {
        $quiz = $this->quizWithQuestions();
        $other = $this->enrolStudent();
        $a1 = $this->submitted($quiz, null, 'Esai siswa satu');
        $a2 = $this->submitted($quiz, $other, 'Esai siswa dua');
        $this->actingAs($this->teacher);
        $list = $this->body($this->get("/kelas/{$this->course}/kuis/$quiz/penilaian"));
        self::assertStringContainsString('Esai Siklus', $list);
        self::assertStringContainsString('2 perlu dinilai', $list);
        $page = $this->body($this->get("/kelas/{$this->course}/kuis/$quiz/penilaian/2"));
        self::assertStringContainsString('Esai siswa satu', $page);
        self::assertStringContainsString('Esai siswa dua', $page);
        $r = $this->post("/kelas/{$this->course}/kuis/$quiz/penilaian/2", ['marks' => [$a1 => '1', $a2 => '0,5'], 'comments' => [$a1 => 'Bagus', $a2 => '']]);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('graded', $this->db->value('SELECT status FROM quiz_attempts WHERE id = ?', [$a1]));
        self::assertSame('graded', $this->db->value('SELECT status FROM quiz_attempts WHERE id = ?', [$a2]));
        self::assertSame(75.0, (float) $this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ? AND user_id = ?', [$quiz, $other['id']]));
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM audit_logs WHERE action = 'grade.manual'"));
        self::assertSame('Bagus', $this->db->value('SELECT comment FROM attempt_answers WHERE attempt_id = ? AND slot = 2', [$a1]));
        // Kosong = tidak diubah; melebihi maxmark → 422.
        $r = $this->post("/kelas/{$this->course}/kuis/$quiz/penilaian/2", ['marks' => [$a1 => '5', $a2 => '']]);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('antara 0 dan 1', $this->body($r));
        self::assertSame(1.0, (float) $this->db->value('SELECT mark FROM attempt_answers WHERE attempt_id = ? AND slot = 2', [$a1]));
    }

    public function test_override_objective_mark_from_review(): void
    {
        $quiz = $this->quizWithQuestions();
        $aid = $this->submitted($quiz);
        $this->actingAs($this->teacher);
        self::assertStringContainsString("/attempt/$aid/nilai/1", $this->body($this->get("/attempt/$aid/tinjau")));
        $r = $this->post("/attempt/$aid/nilai/1", ['mark' => '0,25', 'comment' => 'Kurang teliti']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame(0.25, (float) $this->db->value('SELECT mark FROM attempt_answers WHERE attempt_id = ? AND slot = 1', [$aid]));
        self::assertNotNull($this->db->one("SELECT id FROM audit_logs WHERE action = 'grade.override' AND entity_id = ?", [$aid]));
        $this->actingAs($this->student);
        self::assertSame(403, $this->post("/attempt/$aid/nilai/1", ['mark' => '1'])->getStatusCode());
    }

    public function test_access_control(): void
    {
        $quiz = $this->quizWithQuestions();
        $aid = $this->submitted($quiz);
        $urls = ["/kelas/{$this->course}/topik/{$this->section}/kuis/baru", "/kelas/{$this->course}/kuis/$quiz/ubah", "/kelas/{$this->course}/kuis/$quiz/soal",
            "/kelas/{$this->course}/kuis/$quiz/hasil", "/kelas/{$this->course}/kuis/$quiz/penilaian", "/kelas/{$this->course}/kuis/$quiz/penilaian/2"];
        foreach ([$this->student, $this->createUser('teacher')] as $u) {
            $this->actingAs($u);
            foreach ($urls as $url) {
                self::assertSame(403, $this->get($url)->getStatusCode(), $url);
            }
            self::assertSame(403, $this->post("/kelas/{$this->course}/kuis/$quiz/hapus")->getStatusCode());
        }
        // Guru kelas lain memakai URL kelasnya sendiri dengan ID kuis/attempt kelas ini → 404.
        $other = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        $t2 = $this->createUser('teacher');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher')", [$other, $t2['id']]);
        $this->actingAs($t2);
        self::assertSame(404, $this->get("/kelas/$other/kuis/$quiz/hasil")->getStatusCode());
        self::assertSame(404, $this->post("/kelas/$other/kuis/$quiz/attempt/$aid/hapus")->getStatusCode());
        self::assertSame(403, $this->post("/attempt/$aid/nilai/1", ['mark' => '1'])->getStatusCode());
    }
}
