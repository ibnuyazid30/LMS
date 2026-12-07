<?php
declare(strict_types=1);

namespace Tests\Integration\Auth;

use App\Domain\Quiz\SlotService;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

/** Sesi berakhir setelah sandi direset/diganti; ganti sandi dibatasi percobaannya. */
final class SessionHardeningTest extends HttpTestCase
{
    use QuizFixtures;

    private const PASSWORD = 'rahasia123';

    /** Jalankan $fn sebagai pengguna lain, lalu kembalikan sesi semula (uid + epoch). */
    private function as(array $user, callable $fn): mixed
    {
        $saved = [$this->session->get('uid'), $this->session->get('epoch')];
        $this->actingAs($user);
        $this->session->set('epoch', (int) $this->db->value('SELECT session_epoch FROM users WHERE id = ?', [$user['id']]));
        try {
            return $fn();
        } finally {
            $this->session->set('uid', $saved[0]);
            $this->session->set('epoch', $saved[1]);
        }
    }

    private function login(array $user, string $password = self::PASSWORD): void
    {
        $r = $this->post('/login', ['username' => $user['username'], 'password' => $password]);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
    }

    private function adminResets(array $user, string $password): void
    {
        $admin = $this->createUser('admin');
        $this->as($admin, function () use ($user, $password) {
            $r = $this->post("/admin/pengguna/{$user['id']}/reset-password", ['password' => $password]);
            self::assertSame(302, $r->getStatusCode());
        });
    }

    public function test_admin_password_reset_ends_other_sessions(): void
    {
        $student = $this->createUser('student');
        $this->login($student);
        self::assertSame(200, $this->get('/')->getStatusCode());
        $this->adminResets($student, 'sandibaru1');
        $r = $this->get('/');
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('/login', $r->getHeaderLine('Location'));
        self::assertNull($this->session->get('uid'), 'sesi lama dihancurkan');
    }

    public function test_reset_during_exam_returns_json_401_and_answers_survive(): void
    {
        $this->setUpCourse();
        $quiz = $this->quiz(['questions_per_page' => '5']);
        $this->svc(SlotService::class)->addQuestions($quiz, [$this->mcQuestion(), $this->essayQuestion()]);
        $this->login($this->student);
        $aid = (int) basename($this->post("/kelas/{$this->course}/kuis/$quiz/mulai")->getHeaderLine('Location'));
        $r = $this->postJson("/attempt/$aid/simpan", ['answers' => [['slot' => 2, 'seq' => 1, 'response' => ['answer' => 'Jawaban saya']]]],
            ['X-CSRF-Token' => $this->csrfToken(), 'Accept' => 'application/json']);
        self::assertSame(200, $r->getStatusCode(), $this->body($r));

        $this->adminResets($this->student, 'sandibaru1');

        $r = $this->postJson("/attempt/$aid/simpan", ['answers' => [['slot' => 2, 'seq' => 2, 'response' => ['answer' => 'Lanjutan']]]],
            ['X-CSRF-Token' => $this->csrfToken(), 'Accept' => 'application/json']);
        self::assertSame(401, $r->getStatusCode());
        self::assertStringContainsString('application/json', $r->getHeaderLine('Content-Type'));
        self::assertSame('{"answer": "Jawaban saya"}', $this->db->value('SELECT response::text FROM attempt_answers WHERE attempt_id = ? AND slot = 2', [$aid]));

        $this->login($this->student, 'sandibaru1');
        $r = $this->post('/akun/password', ['current' => 'sandibaru1', 'password' => 'sandiku123', 'password_confirm' => 'sandiku123']);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $r = $this->get("/attempt/$aid");
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('Jawaban saya', $this->body($r));
    }

    public function test_own_password_change_keeps_current_session(): void
    {
        $student = $this->createUser('student');
        $this->login($student);
        $oldEpoch = $this->session->get('epoch');
        $r = $this->post('/akun/password', ['current' => self::PASSWORD, 'password' => 'sandiku123', 'password_confirm' => 'sandiku123']);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        self::assertSame(200, $this->get('/')->getStatusCode(), 'sesi yang dipakai tetap masuk');

        // Sesi di perangkat lain masih membawa epoch lama.
        $this->session->set('epoch', $oldEpoch);
        $r = $this->get('/');
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('/login', $r->getHeaderLine('Location'));
    }

    public function test_password_change_is_throttled(): void
    {
        $student = $this->createUser('student');
        $this->login($student);
        for ($i = 0; $i < 5; $i++) {
            $r = $this->post('/akun/password', ['current' => 'salah-' . $i, 'password' => 'sandiku123', 'password_confirm' => 'sandiku123']);
            self::assertSame(422, $r->getStatusCode());
        }
        $r = $this->post('/akun/password', ['current' => self::PASSWORD, 'password' => 'sandiku123', 'password_confirm' => 'sandiku123']);
        self::assertSame(429, $r->getStatusCode());
        self::assertStringContainsString('Terlalu banyak percobaan', $this->body($r));
        $hash = (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$student['id']]);
        self::assertTrue(password_verify(self::PASSWORD, $hash), 'sandi tidak berubah');
    }

    public function test_rehash_on_login_does_not_end_the_new_session(): void
    {
        // Hash lama berparameter lemah → AuthService me-rehash saat login; sesi baru harus tetap sah.
        $student = $this->createUser('student');
        $this->login($student);
        self::assertSame(200, $this->get('/')->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT session_epoch FROM users WHERE id = ?', [$student['id']]));
    }
}
