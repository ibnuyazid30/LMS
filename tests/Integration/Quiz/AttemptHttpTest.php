<?php
declare(strict_types=1);

namespace Tests\Integration\Quiz;

use App\Domain\Question\QuestionService;
use App\Domain\Quiz\QuizSettings;
use App\Domain\Quiz\SlotService;
use App\Worker\Worker;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

final class AttemptHttpTest extends HttpTestCase
{
    use QuizFixtures;

    private int $quizId;
    private int $mc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse();
        $this->quizId = $this->quiz(['title' => 'Ulangan Harian 1', 'intro' => '<p>Kerjakan sendiri.</p>', 'questions_per_page' => '1']);
        $this->mc = $this->mcQuestion(null, 'PG', ['questiontext' => '<p>Berapa 1+1? <img src="@@PLUGINFILE@@/gambar.png"></p>',
            'files' => [['area' => 'questiontext', 'name' => 'gambar.png', 'content' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==')],
                ['area' => 'answerfeedback:0', 'name' => 'kunci.png', 'content' => 'rahasia']]]);
        $this->svc(SlotService::class)->addQuestions($this->quizId, [$this->mc, $this->essayQuestion()]);
    }

    private function startAttempt(array $form = [], ?array $user = null): int
    {
        $this->actingAs($user ?? $this->student);
        $r = $this->post("/kelas/{$this->course}/kuis/{$this->quizId}/mulai", $form);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        self::assertMatchesRegularExpression('#^/attempt/(\d+)$#', $r->getHeaderLine('Location'));
        return (int) basename($r->getHeaderLine('Location'));
    }

    private function json(int $aid, array $data, ?string $csrf = null): array
    {
        $r = $this->postJson("/attempt/$aid/simpan", $data, ['X-CSRF-Token' => $csrf ?? $this->csrfToken()]);
        self::assertSame(200, $r->getStatusCode(), $this->body($r));
        return json_decode($this->body($r), true);
    }

    public function test_course_page_lists_quiz_and_quiz_page_has_start_button(): void
    {
        $this->actingAs($this->student);
        self::assertStringContainsString("/kelas/{$this->course}/kuis/{$this->quizId}", $this->body($this->get("/kelas/{$this->course}")));
        $html = $this->body($this->get("/kelas/{$this->course}/kuis/{$this->quizId}"));
        self::assertStringContainsString('Ulangan Harian 1', $html);
        self::assertStringContainsString('Kerjakan sendiri.', $html);
        self::assertStringContainsString('Mulai mengerjakan', $html);
    }

    public function test_hidden_quiz_is_404_for_students(): void
    {
        $this->db->exec('UPDATE course_items SET visible = false WHERE quiz_id = ?', [$this->quizId]);
        $this->actingAs($this->student);
        self::assertSame(404, $this->get("/kelas/{$this->course}/kuis/{$this->quizId}")->getStatusCode());
        self::assertSame(404, $this->post("/kelas/{$this->course}/kuis/{$this->quizId}/mulai")->getStatusCode());
    }

    public function test_password_required_to_start(): void
    {
        $this->db->exec('UPDATE quizzes SET password_hash = ? WHERE id = ?', [password_hash('kunci', PASSWORD_ARGON2ID), $this->quizId]);
        $this->actingAs($this->student);
        $r = $this->post("/kelas/{$this->course}/kuis/{$this->quizId}/mulai", ['password' => 'salah']);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('kata sandi', $this->body($r));
        $this->startAttempt(['password' => 'kunci']);
    }

    public function test_ip_restriction_blocks_start(): void
    {
        $this->db->exec("UPDATE quizzes SET ip_subnets = '192.168.0.0/16' WHERE id = ?", [$this->quizId]);
        $this->actingAs($this->student);
        $r = $this->post("/kelas/{$this->course}/kuis/{$this->quizId}/mulai");
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('jaringan sekolah', $this->body($r));
    }

    public function test_attempt_page_has_question_but_no_answer_key(): void
    {
        $aid = $this->startAttempt();
        $html = $this->body($this->get("/attempt/$aid"));
        self::assertStringContainsString('Berapa 1+1?', $html);
        self::assertStringContainsString("/attempt/$aid/file/", $html);
        self::assertStringContainsString('name="q[1][answer]"', $html);
        self::assertStringNotContainsString('Umpan A', $html);
        self::assertStringNotContainsString('100%', $html);
        self::assertStringNotContainsString('__ATTEMPT__', $html);
        self::assertStringContainsString('data-attempt="' . $aid . '"', $html);
    }

    public function test_form_post_saves_and_navigates(): void
    {
        $aid = $this->startAttempt();
        $r = $this->post("/attempt/$aid/halaman", ['page' => '0', 'q' => [1 => ['answer' => '0']], 'goto' => 'page:1']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame("/attempt/$aid?hal=1", $r->getHeaderLine('Location'));
        self::assertSame('{"answer": 0}', $this->db->value('SELECT response::text FROM attempt_answers WHERE attempt_id = ? AND slot = 1', [$aid]));
        self::assertStringContainsString('Jelaskan.', $this->body($this->get("/attempt/$aid?hal=1")));
    }

    public function test_json_save_and_csrf(): void
    {
        $aid = $this->startAttempt();
        $res = $this->json($aid, ['answers' => [['slot' => 2, 'seq' => 5, 'response' => ['answer' => 'Karena...']]], 'events' => []]);
        self::assertSame([2], $res['saved']);
        self::assertSame('in_progress', $res['status']);
        self::assertArrayHasKey('remaining', $res);
        $r = $this->postJson("/attempt/$aid/simpan", ['answers' => []]);
        self::assertSame(419, $r->getStatusCode(), 'tanpa header CSRF ditolak');
    }

    public function test_autosave_releases_session_lock_before_saving(): void
    {
        $aid = $this->startAttempt();
        $csrf = $this->csrfToken();
        $this->session->closed = false;
        $res = $this->json($aid, ['answers' => [['slot' => 2, 'seq' => 9, 'response' => ['answer' => 'Isi']]]], $csrf);
        self::assertSame([2], $res['saved']);
        self::assertTrue($this->session->closed, 'lock session dilepas sebelum UPSERT (spec 5.1 langkah 4)');
    }

    public function test_summary_submit_and_review_respects_options(): void
    {
        $aid = $this->startAttempt();
        $this->json($aid, ['answers' => [['slot' => 1, 'seq' => 5, 'response' => ['answer' => '0']]]]);
        $html = $this->body($this->get("/attempt/$aid/ringkasan"));
        self::assertStringContainsString('Sudah dijawab', $html);
        self::assertStringContainsString('Belum dijawab', $html);
        $this->json($aid, ['answers' => [['slot' => 2, 'seq' => 6, 'response' => ['answer' => 'Karena dua.']]]]);
        $r = $this->post("/attempt/$aid/kirim");
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('submitted', $this->db->value('SELECT status FROM quiz_attempts WHERE id = ?', [$aid]));
        $this->svc(Worker::class)->runOnce(1);
        // Default after_submit: respons & nilai tampil, kunci & umpan balik belum.
        $html = $this->body($this->get("/attempt/$aid/tinjau"));
        self::assertStringContainsString('Berapa 1+1?', $html);
        self::assertStringContainsString('Menunggu penilaian', $html, 'esai belum dinilai');
        self::assertStringNotContainsString('Umpan A', $html);
        self::assertStringNotContainsString('Jawaban benar', $html);
        self::assertSame(404, $this->get("/attempt/$aid/file/" . $this->versionId() . '/answerfeedback%3A0/kunci.png')->getStatusCode());
        // Guru mengizinkan umpan balik setelah dikirim.
        $review = QuizSettings::DEFAULT_REVIEW;
        $review['after_submit']['feedback'] = true;
        $review['after_submit']['correct'] = true;
        $this->db->exec('UPDATE quizzes SET review_options = ? WHERE id = ?', [json_encode($review), $this->quizId]);
        $html = $this->body($this->get("/attempt/$aid/tinjau"));
        self::assertStringContainsString('Umpan A', $html);
        self::assertStringContainsString('Jawaban benar', $html);
        self::assertSame(200, $this->get("/attempt/$aid/file/" . $this->versionId() . '/answerfeedback%3A0/kunci.png')->getStatusCode());
    }

    private function versionId(): int
    {
        return (int) $this->db->value('SELECT current_version_id FROM questions WHERE id = ?', [$this->mc]);
    }

    public function test_question_file_served_to_owner(): void
    {
        $aid = $this->startAttempt();
        $r = $this->get("/attempt/$aid/file/" . $this->versionId() . '/questiontext/gambar.png');
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('sandbox', $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame(404, $this->get("/attempt/$aid/file/999999/questiontext/gambar.png")->getStatusCode());
    }

    public function test_other_students_and_other_teachers_are_forbidden(): void
    {
        $aid = $this->startAttempt();
        $vid = $this->versionId();
        $mallory = $this->enrolStudent();
        $outsider = $this->createUser('teacher');
        foreach ([$mallory, $outsider] as $u) {
            $this->actingAs($u);
            foreach (["/attempt/$aid", "/attempt/$aid/ringkasan", "/attempt/$aid/tinjau", "/attempt/$aid/file/$vid/questiontext/gambar.png"] as $url) {
                self::assertSame(403, $this->get($url)->getStatusCode(), $url);
            }
            self::assertSame(403, $this->post("/attempt/$aid/kirim")->getStatusCode());
            self::assertSame(403, $this->post("/attempt/$aid/halaman", ['page' => '0'])->getStatusCode());
            self::assertSame(403, $this->postJson("/attempt/$aid/simpan", ['answers' => []], ['X-CSRF-Token' => $this->csrfToken()])->getStatusCode());
        }
        self::assertSame(404, $this->get('/attempt/999999')->getStatusCode());
        // Guru kelas boleh meninjau.
        $this->post("/attempt/$aid/kirim");
        $this->actingAs($this->student);
        $this->post("/attempt/$aid/kirim");
        $this->actingAs($this->teacher);
        self::assertSame(200, $this->get("/attempt/$aid/tinjau")->getStatusCode());
    }

    public function test_teacher_cannot_start_attempt(): void
    {
        $this->actingAs($this->teacher);
        self::assertSame(403, $this->post("/kelas/{$this->course}/kuis/{$this->quizId}/mulai")->getStatusCode());
    }

    public function test_question_edit_during_attempt_keeps_old_version_on_page(): void
    {
        $aid = $this->startAttempt();
        $svc = $this->svc(QuestionService::class);
        $q = $svc->load($this->mc);
        $q['questiontext'] = '<p>Teks baru</p>';
        $svc->update($this->mc, $q, (int) $this->teacher['id'], []);
        $html = $this->body($this->get("/attempt/$aid"));
        self::assertStringContainsString('Berapa 1+1?', $html);
        self::assertStringNotContainsString('Teks baru', $html);
    }
}
