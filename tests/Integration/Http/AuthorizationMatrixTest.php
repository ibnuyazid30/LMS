<?php
declare(strict_types=1);

namespace Tests\Integration\Http;

use App\Domain\Grade\ManualGrades;
use App\Domain\Job\JobRepository;
use App\Domain\Question\CategoryRepository;
use App\Domain\Quiz\SlotService;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\FileFixtures;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

/**
 * Matriks otorisasi untuk SELURUH rute aplikasi (spec §1 anti-tujuan: siswa/guru tidak boleh
 * melihat atau mengubah milik orang lain). Rute baru wajib diklasifikasikan di sini.
 *
 * Kelas B diisi data bertanda "RAHASIA-B"; tanda itu tidak boleh muncul di respons untuk guru/siswa A,
 * dan sidik jari data kelas B tidak boleh berubah oleh permintaan apa pun dari pengguna A.
 */
final class AuthorizationMatrixTest extends HttpTestCase
{
    use QuizFixtures;

    private const MARKER = 'RAHASIA-B';

    /** Rute kelas yang boleh dibuka siswa ter-enrol (metode + pola tanpa regex, relatif ke /kelas/{id}). */
    private const STUDENT_COURSE_ROUTES = [
        'GET ', 'GET /materi/{mid}', 'GET /materi/{mid}/unduh', 'GET /materi/{mid}/pdf',
        'GET /kuis/{qid}', 'POST /kuis/{qid}/mulai', 'GET /nilai', 'POST /materi/{mid}/scorm',
    ];

    /** @var array<string,mixed> */
    private array $A;
    /** @var array<string,mixed> */
    private array $B;
    private array $outsider;
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse('KLS-A');
        $this->A = $this->build('Kelas A');
        $this->setUpCourse('KLS-B');
        $this->B = $this->build(self::MARKER);
        $this->outsider = $this->createUser('teacher');
        $this->admin = $this->createUser('admin');
        $this->session->remove('uid');
    }

    /** @return array<string,mixed> */
    private function build(string $tag): array
    {
        $c = $this->course;
        $this->db->exec('UPDATE sections SET title = ? WHERE id = ?', ["$tag topik", $this->section]);
        $sub = $this->svc(CategoryRepository::class)->create($c, $this->top, "$tag kategori", '');
        $question = $this->mcQuestion($sub, "$tag soal");
        $essay = $this->essayQuestion($sub, "$tag esai");
        $quiz = $this->quiz(['title' => "$tag kuis", 'questions_per_page' => '5']);
        $this->svc(SlotService::class)->addQuestions($quiz, [$question, $essay]);

        $this->actingAs($this->teacher);
        $r = $this->request('POST', "/kelas/$c/topik/{$this->section}/materi/baru",
            ['kind' => 'document', 'title' => "$tag materi", 'description' => '', 'visible' => '1'], [],
            ['file' => $this->uploaded(FileFixtures::pdf(), 'materi.pdf')]);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $material = (int) $this->db->value('SELECT max(id) FROM materials WHERE course_id = ?', [$c]);

        $this->actingAs($this->student);
        $r = $this->post("/kelas/$c/kuis/$quiz/mulai");
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $attempt = (int) basename($r->getHeaderLine('Location'));
        $this->postJson("/attempt/$attempt/simpan", ['answers' => [['slot' => 2, 'seq' => 1, 'response' => ['answer' => "$tag jawaban"]]]],
            ['X-CSRF-Token' => $this->csrfToken()]);
        $this->post("/attempt/$attempt/kirim");

        // Rombel berlaku se-sekolah (guru boleh menghubungkan rombel mana pun), jadi namanya tidak diberi tanda rahasia.
        $cohort = $this->db->insert('cohorts', ['code' => "RB-$c", 'name' => "Rombel $c"]);
        $this->db->exec('INSERT INTO course_cohorts (course_id, cohort_id) VALUES (?, ?)', [$c, $cohort]);
        $job = $this->svc(JobRepository::class)->create('import_questions', (int) $this->teacher['id'], ['course_id' => $c, 'category_id' => $sub]);
        $kid = $this->svc(ManualGrades::class)->create($c, "$tag kolom nilai", 100.0);
        $this->db->exec('INSERT INTO manual_grades (item_id, user_id, grade) VALUES (?, ?, 77)', [$kid, $this->student['id']]);

        return [
            'id' => $c, 'sid' => $this->section, 'mid' => $material, 'quiz' => $quiz, 'question' => $question,
            'slid' => (int) $this->db->value('SELECT min(id) FROM quiz_slots WHERE quiz_id = ?', [$quiz]),
            'cat' => $sub, 'top' => $this->top, 'aid' => $attempt, 'job' => $job, 'cohort' => $cohort, 'kid' => $kid,
            'vid' => (int) $this->db->value('SELECT current_version_id FROM questions WHERE id = ?', [$question]),
            'items' => array_map('intval', array_column($this->db->all('SELECT id FROM course_items WHERE course_id = ?', [$c]), 'id')),
            'teacher' => $this->teacher, 'student' => $this->student,
        ];
    }

    // ------------------------------------------------------------------ rute & klasifikasi

    /** @return list<array{method:string, pattern:string, plain:string}> */
    private function routes(): array
    {
        $out = [];
        foreach ($this->app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $pattern = $route->getPattern();
                $out[] = ['method' => $method, 'pattern' => $pattern, 'plain' => (string) preg_replace('/\{(\w+):[^{}]*(?:\{[^}]*\}[^{}]*)*\}/', '{$1}', $pattern)];
            }
        }
        return $out;
    }

    private static function classify(string $method, string $plain): ?string
    {
        if (in_array($plain, ['/health', '/login'], true) || str_starts_with($plain, '/konten/')) {
            return 'public';
        }
        if (in_array($plain, ['/', '/logout', '/akun/password'], true)) {
            return 'any_user';
        }
        if (str_starts_with($plain, '/admin/')) {
            return 'admin';
        }
        if (str_starts_with($plain, '/kelas/{id}')) {
            $rel = $method . ' ' . substr($plain, strlen('/kelas/{id}'));
            return in_array($rel, self::STUDENT_COURSE_ROUTES, true) ? 'course_student' : 'course_teacher';
        }
        if (str_starts_with($plain, '/attempt/{aid}')) {
            return $plain === '/attempt/{aid}/nilai/{slot}' ? 'attempt_teacher' : 'attempt';
        }
        return null;
    }

    /** @param array<string,mixed> $ids @param array<string,mixed> $course */
    private function url(string $plain, array $course, array $ids): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($plain, $course, $ids): string {
            return (string) match ($m[1]) {
                'id' => match (true) {
                    str_starts_with($plain, '/admin/pengguna') => $ids['student']['id'],
                    str_starts_with($plain, '/admin/rombel') => $ids['cohort'],
                    str_starts_with($plain, '/admin/impor') => $ids['job'],
                    default => $course['id'],
                },
                'qid' => str_contains($plain, '/bank-soal/') ? $ids['question'] : $ids['quiz'],
                'cid' => str_contains($plain, '/bank-soal/') ? $ids['cat'] : $ids['cohort'],
                'uid' => $ids['student']['id'],
                'jid' => $ids['job'],
                'slot' => 2,
                'area' => 'questiontext',
                'file' => 'x.png',
                default => $ids[$m[1]],
            };
        }, $plain);
    }

    private function hit(string $method, string $url, array $form = []): ResponseInterface
    {
        return $method === 'GET' ? $this->get($url) : $this->post($url, $form);
    }

    /** Sidik jari semua data milik satu kelas. */
    private function fingerprint(int $course): string
    {
        $c = (int) $course;
        return (string) $this->db->value("SELECT md5(concat_ws('|',
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM courses x WHERE id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM sections x WHERE course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM materials x WHERE course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM course_items x WHERE course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM quizzes x WHERE course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM quiz_slots x JOIN quizzes q ON q.id = x.quiz_id WHERE q.course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM question_categories x WHERE course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM questions x JOIN question_categories k ON k.id = x.category_id WHERE k.course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.user_id) FROM course_members x WHERE course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.cohort_id) FROM course_cohorts x WHERE course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM quiz_attempts x JOIN quizzes q ON q.id = x.quiz_id WHERE q.course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.attempt_id, x.slot) FROM attempt_answers x JOIN quiz_attempts a ON a.id = x.attempt_id
                JOIN quizzes q ON q.id = a.quiz_id WHERE q.course_id = $c),
            (SELECT string_agg(x::text, ',' ORDER BY x.id) FROM users x)
        ))");
    }

    /** Jumlah keterkaitan lintas kelas (soal/kategori/topik/item kelas lain) — harus selalu 0. */
    private function crossLinks(): int
    {
        return (int) $this->db->value('SELECT
            (SELECT count(*) FROM quiz_slots s JOIN quizzes q ON q.id = s.quiz_id JOIN questions qq ON qq.id = s.question_id
                JOIN question_categories k ON k.id = qq.category_id WHERE k.course_id <> q.course_id)
          + (SELECT count(*) FROM quiz_slots s JOIN quizzes q ON q.id = s.quiz_id JOIN question_categories k ON k.id = s.random_category_id
                WHERE k.course_id <> q.course_id)
          + (SELECT count(*) FROM question_categories k JOIN question_categories p ON p.id = k.parent_id WHERE p.course_id <> k.course_id)
          + (SELECT count(*) FROM course_items i JOIN sections s ON s.id = i.section_id WHERE s.course_id <> i.course_id)
          + (SELECT count(*) FROM course_items i JOIN materials m ON m.id = i.material_id WHERE m.course_id <> i.course_id)
          + (SELECT count(*) FROM course_items i JOIN quizzes q ON q.id = i.quiz_id WHERE q.course_id <> i.course_id)');
    }

    private static function denied(ResponseInterface $r): bool
    {
        return in_array($r->getStatusCode(), [403, 404], true);
    }

    /** Isian body yang menyelipkan ID milik kelas B ke formulir kelas A. */
    private function bodyWithForeignIds(): array
    {
        $b = $this->B;
        return [
            'ids' => array_merge([$b['question'], $b['slid'], $b['sid']], $b['items']),
            'target' => $b['cat'], 'parent_id' => $b['cat'], 'category_id' => $b['cat'], 'parent' => $b['sid'],
            'marks' => [$b['aid'] => '0'], 'comments' => [$b['aid'] => 'diubah'],
            'title' => 'Judul', 'name' => 'Nama', 'count' => '1', 'maxmark' => '1', 'username' => $b['student']['username'],
        ];
    }

    // ------------------------------------------------------------------ tes

    public function test_every_route_is_classified(): void
    {
        $missing = [];
        foreach ($this->routes() as $r) {
            if (self::classify($r['method'], $r['plain']) === null) {
                $missing[] = $r['method'] . ' ' . $r['pattern'];
            }
        }
        self::assertSame([], $missing, 'rute baru harus diklasifikasikan di AuthorizationMatrixTest');
    }

    public function test_anonymous_is_sent_to_login(): void
    {
        $bad = [];
        foreach ($this->routes() as $r) {
            if (self::classify($r['method'], $r['plain']) === 'public') {
                continue;
            }
            $res = $this->hit($r['method'], $this->url($r['plain'], $this->A, $this->A));
            if ($res->getStatusCode() !== 302 || $res->getHeaderLine('Location') !== '/login') {
                $bad[] = "{$r['method']} {$r['plain']} → {$res->getStatusCode()} {$res->getHeaderLine('Location')}";
            }
        }
        self::assertSame([], $bad);
    }

    public function test_non_admin_cannot_reach_admin(): void
    {
        $before = $this->fingerprint($this->A['id']);
        $bad = [];
        foreach ([$this->A['teacher'], $this->A['student']] as $user) {
            $this->actingAs($user);
            foreach ($this->routes() as $r) {
                if (self::classify($r['method'], $r['plain']) === 'admin') {
                    $res = $this->hit($r['method'], $this->url($r['plain'], $this->A, $this->A), $this->bodyWithForeignIds());
                    if ($res->getStatusCode() !== 403) {
                        $bad[] = "{$user['role']} {$r['method']} {$r['plain']} → {$res->getStatusCode()}";
                    }
                }
            }
        }
        self::assertSame([], $bad);
        self::assertSame($before, $this->fingerprint($this->A['id']));
    }

    public function test_outsider_teacher_cannot_touch_course(): void
    {
        $this->assertDeniedFor($this->outsider, ['course_student', 'course_teacher', 'attempt', 'attempt_teacher'], $this->A, $this->A);
    }

    public function test_student_cannot_use_teacher_routes(): void
    {
        $this->assertDeniedFor($this->A['student'], ['course_teacher', 'attempt_teacher'], $this->A, $this->A);
    }

    public function test_teacher_cannot_open_other_course_attempts(): void
    {
        $this->assertDeniedFor($this->B['teacher'], ['attempt', 'attempt_teacher'], $this->A, $this->A);
    }

    public function test_teacher_cannot_reach_other_course_resources_via_own_course(): void
    {
        $this->assertForeignIdsDenied($this->A['teacher'], ['course_student', 'course_teacher']);
    }

    public function test_student_cannot_reach_other_course_resources_via_own_course(): void
    {
        $this->assertForeignIdsDenied($this->A['student'], ['course_student']);
    }

    public function test_teacher_cannot_smuggle_foreign_ids_in_query_or_body(): void
    {
        $before = $this->fingerprint($this->B['id']);
        $this->actingAs($this->A['teacher']);
        $leaks = [];
        $routes = $this->routes();
        // Rute penghapus terakhir, supaya data A masih ada saat rute lain dicoba.
        usort($routes, fn ($x, $y) => (int) str_contains($x['plain'], 'hapus') <=> (int) str_contains($y['plain'], 'hapus'));
        foreach ($routes as $r) {
            if (!in_array(self::classify($r['method'], $r['plain']), ['course_student', 'course_teacher'], true)) {
                continue;
            }
            $url = $this->url($r['plain'], $this->A, $this->A);
            $res = $r['method'] === 'GET'
                ? $this->get($url . '?kategori=' . $this->B['cat'] . '&versi=' . $this->B['vid'] . '&status=semua')
                : $this->post($url, $this->bodyWithForeignIds());
            if (str_contains($this->body($res), self::MARKER)) {
                $leaks[] = "{$r['method']} {$r['plain']} menampilkan data kelas B";
            }
            if ($res->getStatusCode() >= 500) {
                $leaks[] = "{$r['method']} {$r['plain']} → {$res->getStatusCode()}";
            }
        }
        self::assertSame([], $leaks);
        self::assertSame($before, $this->fingerprint($this->B['id']), 'data kelas B berubah');
        self::assertSame(0, $this->crossLinks(), 'ada keterkaitan lintas kelas');
    }

    /** @param list<string> $classes */
    private function assertDeniedFor(array $user, array $classes, array $course, array $ids): void
    {
        $before = $this->fingerprint($course['id']);
        $this->actingAs($user);
        $bad = [];
        foreach ($this->routes() as $r) {
            if (!in_array(self::classify($r['method'], $r['plain']), $classes, true)) {
                continue;
            }
            $res = $this->hit($r['method'], $this->url($r['plain'], $course, $ids), $this->bodyWithForeignIds());
            if (!self::denied($res) || str_contains($this->body($res), 'Kelas A')) {
                $bad[] = "{$r['method']} {$r['plain']} → {$res->getStatusCode()}";
            }
        }
        self::assertSame([], $bad);
        self::assertSame($before, $this->fingerprint($course['id']), 'data kelas berubah');
    }

    /** URL kelas A, tetapi ID sumber daya (topik, materi, kuis, soal, ...) milik kelas B. */
    private function assertForeignIdsDenied(array $user, array $classes): void
    {
        $before = $this->fingerprint($this->B['id']);
        $this->actingAs($user);
        $bad = [];
        foreach ($this->routes() as $r) {
            if (!in_array(self::classify($r['method'], $r['plain']), $classes, true) || !preg_match('/\{(?!id\})\w+\}/', $r['plain'])) {
                continue;
            }
            $res = $this->hit($r['method'], $this->url($r['plain'], $this->A, $this->B), []);
            if (!self::denied($res) || str_contains($this->body($res), self::MARKER)) {
                $bad[] = "{$r['method']} {$r['plain']} → {$res->getStatusCode()}";
            }
        }
        self::assertSame([], $bad);
        self::assertSame($before, $this->fingerprint($this->B['id']), 'data kelas B berubah');
        self::assertSame(0, $this->crossLinks());
    }
}
