<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Course\CourseAccess;
use App\Domain\Question\QuestionRepository;
use App\Domain\Question\QuestionService;
use App\Domain\Quiz\AttemptForbidden;
use App\Domain\Quiz\AttemptRepository;
use App\Domain\Quiz\AttemptService;
use App\Domain\Quiz\Grader;
use App\Domain\Quiz\QuestionRenderer;
use App\Domain\Quiz\QuizRepository;
use App\Domain\Quiz\ReviewPolicy;
use App\Http\AttemptView;
use App\Http\QuestionFiles;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Clock;
use App\Infra\Storage\Storage;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Pengerjaan, ringkasan, pengiriman, dan tinjauan attempt. Hanya pemilik attempt yang boleh
 * mengerjakan; guru/admin kelas boleh meninjau. Siapa pun selain itu mendapat 403.
 */
final class AttemptController extends Controller
{
    /** Area file soal yang selalu boleh dibuka siswa selama/sesudah attempt. */
    private const OPEN_AREAS = '/^(questiontext|answer:\d+|subquestion:\d+|responsetemplate)$/';
    private const FEEDBACK_AREAS = '/^(answerfeedback:\d+|generalfeedback|correctfeedback|partiallycorrectfeedback|incorrectfeedback|hint:\d+)$/';

    public function __construct(
        private View $view,
        private AttemptRepository $attempts,
        private AttemptService $service,
        private QuizRepository $quizzes,
        private QuestionRenderer $renderer,
        private QuestionService $questions,
        private QuestionRepository $questionRepo,
        private CourseAccess $access,
        private SessionStore $session,
        private Storage $storage,
        private Clock $clock,
    ) {
    }

    public function page(Request $request, Response $response, array $args): Response
    {
        [$attempt, $quiz] = $this->own($request, $args);
        if ($attempt['status'] !== 'in_progress' || $this->service->expired($attempt)) {
            $this->closeIfExpired($attempt);
            return $this->redirect($response, "/attempt/{$attempt['id']}/tinjau");
        }
        $pages = array_values(array_unique(array_map(fn ($s) => (int) $s['page'], $attempt['layout'])));
        $page = (int) ($request->getQueryParams()['hal'] ?? 0);
        if (!in_array($page, $pages, true)) {
            $page = $pages[0];
        }
        $answers = $this->attempts->answers((int) $attempt['id']);
        $slots = [];
        $nav = [];
        foreach ($attempt['layout'] as $s) {
            $n = (int) $s['slot'];
            $nav[] = ['slot' => $n, 'page' => (int) $s['page'], 'answered' => Grader::isAnswered($s['qtype'], $answers[$n]['response'] ?? []), 'info' => $s['qtype'] === 'description'];
            if ((int) $s['page'] === $page) {
                $parts = $this->renderer->parts((int) $quiz['id'], (int) $s['question_id'], (int) $s['version_id'], (int) $attempt['id']);
                $slots[] = AttemptView::slot($s, $parts, $answers[$n] ?? null);
            }
        }
        return $this->view->render($response, 'attempt/page.twig', [
            'attempt' => $attempt,
            'quiz' => $quiz,
            'course' => ['id' => (int) $quiz['course_id']],
            'slots' => $slots,
            'nav' => $nav,
            'page' => $page,
            'prev' => $this->neighbour($pages, $page, -1),
            'next' => $this->neighbour($pages, $page, 1),
            'remaining' => $this->service->remaining($attempt),
            'numbers' => $this->numbers($attempt['layout']),
        ]);
    }

    /** Simpan halaman lewat form biasa (tanpa JS) lalu pindah sesuai tombol. */
    public function savePage(Request $request, Response $response, array $args): Response
    {
        [$attempt] = $this->own($request, $args);
        $in = $this->input($request);
        $page = (int) $this->str($in, 'page');
        $seq = (int) $this->str($in, 'seq');
        $seq = $seq > 0 ? $seq : (int) floor(microtime(true) * 1000);
        $raw = is_array($in['q'] ?? null) ? $in['q'] : [];
        $answers = [];
        foreach ($attempt['layout'] as $s) {
            // Semua soal di halaman ini dikirim, termasuk yang dikosongkan (mis. kotak centang dilepas).
            if ((int) $s['page'] === $page && $s['qtype'] !== 'description') {
                $answers[] = ['slot' => (int) $s['slot'], 'seq' => $seq, 'response' => $raw[$s['slot']] ?? []];
            }
        }
        $userId = (int) $this->user($request)['id'];
        $goto = $this->str($in, 'goto');
        if ($goto === 'finish') {
            $this->service->submit((int) $attempt['id'], $userId, $answers);
            return $this->redirect($response, "/attempt/{$attempt['id']}/tinjau");
        }
        $result = $this->service->save((int) $attempt['id'], $userId, $answers);
        if ($result['status'] !== 'in_progress') {
            $this->session->flash('error', 'Waktu mengerjakan sudah habis; jawaban yang sudah tersimpan telah dikirim.');
            return $this->redirect($response, "/attempt/{$attempt['id']}/tinjau");
        }
        if ($goto === 'summary') {
            return $this->redirect($response, "/attempt/{$attempt['id']}/ringkasan");
        }
        $to = preg_match('/^page:(\d+)$/', $goto, $m) ? (int) $m[1] : $page;
        return $this->redirect($response, "/attempt/{$attempt['id']}?hal=$to");
    }

    /** Autosave JSON dari attempt.js. */
    public function saveJson(Request $request, Response $response, array $args): Response
    {
        // Session (auth + CSRF) sudah dibaca: lepas lock Redis sekarang, supaya permintaan lain
        // dari siswa yang sama (pindah halaman, keepalive) tidak menunggu UPSERT selesai.
        $this->session->close();
        $in = $this->input($request);
        $answers = array_values(array_filter(is_array($in['answers'] ?? null) ? $in['answers'] : [], 'is_array'));
        $events = array_values(array_filter(is_array($in['events'] ?? null) ? $in['events'] : [], 'is_array'));
        try {
            $result = $this->service->save((int) $args['aid'], (int) $this->user($request)['id'], array_slice($answers, 0, 200), $events);
        } catch (AttemptForbidden) {
            return $this->json($response, ['error' => 'Attempt tidak ditemukan.'], 403);
        }
        return $this->json($response, $result)->withHeader('Cache-Control', 'no-store');
    }

    public function summary(Request $request, Response $response, array $args): Response
    {
        [$attempt, $quiz] = $this->own($request, $args);
        if ($attempt['status'] !== 'in_progress' || $this->service->expired($attempt)) {
            $this->closeIfExpired($attempt);
            return $this->redirect($response, "/attempt/{$attempt['id']}/tinjau");
        }
        $answers = $this->attempts->answers((int) $attempt['id']);
        $rows = [];
        foreach ($attempt['layout'] as $s) {
            if ($s['qtype'] !== 'description') {
                $rows[] = ['slot' => (int) $s['slot'], 'page' => (int) $s['page'], 'answered' => Grader::isAnswered($s['qtype'], $answers[(int) $s['slot']]['response'] ?? [])];
            }
        }
        return $this->view->render($response, 'attempt/summary.twig', [
            'attempt' => $attempt, 'quiz' => $quiz, 'rows' => $rows, 'numbers' => $this->numbers($attempt['layout']),
            'remaining' => $this->service->remaining($attempt),
        ]);
    }

    public function submit(Request $request, Response $response, array $args): Response
    {
        [$attempt] = $this->own($request, $args);
        $this->service->submit((int) $attempt['id'], (int) $this->user($request)['id']);
        $this->session->flash('success', 'Jawaban sudah dikirim.');
        return $this->redirect($response, "/attempt/{$attempt['id']}/tinjau");
    }

    public function review(Request $request, Response $response, array $args): Response
    {
        [$attempt, $quiz, $teacher] = $this->viewer($request, $args);
        if (!$teacher && ($attempt['status'] === 'in_progress' && !$this->service->expired($attempt))) {
            return $this->redirect($response, "/attempt/{$attempt['id']}");
        }
        if (!$teacher) {
            $this->closeIfExpired($attempt);
            $attempt = $this->attempts->find((int) $attempt['id']);
        }
        $policy = $teacher ? ReviewPolicy::ALL : ReviewPolicy::forStudent($quiz, $attempt, $this->clock->now());
        $answers = $this->attempts->answers((int) $attempt['id']);
        $slots = [];
        foreach ($attempt['layout'] as $s) {
            $parts = $this->renderer->parts((int) $quiz['id'], (int) $s['question_id'], (int) $s['version_id'], (int) $attempt['id']);
            $q = $feedback = null;
            if ($policy['correct'] || $policy['feedback']) {
                $q = $this->questions->load((int) $s['question_id'], (int) $s['version_id']);
                $feedback = $this->renderer->feedback($q, (int) $attempt['id']);
            }
            $slots[] = AttemptView::slot($s, $parts, $answers[(int) $s['slot']] ?? null, $policy, $feedback, $q);
        }
        $grade = $attempt['status'] === 'graded' && (float) $attempt['max_sumgrades'] > 0
            ? max(0, (float) $attempt['sumgrades']) / (float) $attempt['max_sumgrades'] * (float) $quiz['max_grade'] : null;
        return $this->view->render($response, 'attempt/review.twig', [
            'attempt' => $attempt, 'quiz' => $quiz, 'slots' => $slots, 'policy' => $policy, 'teacher' => $teacher,
            'grade' => $grade, 'numbers' => $this->numbers($attempt['layout']), 'course' => ['id' => (int) $quiz['course_id']],
        ]);
    }

    public function file(Request $request, Response $response, array $args): Response
    {
        [$attempt, $quiz, $teacher] = $this->viewer($request, $args);
        $versionId = (int) $args['vid'];
        $this->notFoundUnless(in_array($versionId, array_map('intval', array_column($attempt['layout'], 'version_id')), true), $request);
        $area = (string) $args['area'];
        $allowed = $teacher || preg_match(self::OPEN_AREAS, $area)
            || (preg_match(self::FEEDBACK_AREAS, $area) && ReviewPolicy::forStudent($quiz, $attempt, $this->clock->now())['feedback']);
        $this->notFoundUnless($allowed, $request);
        $file = $this->questionRepo->fileFor($versionId, $area, (string) $args['file']);
        $this->notFoundUnless($file, $request);
        return QuestionFiles::serve($this->storage, $response, $file, (string) $args['file']);
    }

    // ------------------------------------------------------------------

    /** Attempt milik pengguna ini. @return array{0:array,1:array} */
    private function own(Request $request, array $args): array
    {
        [$attempt, $quiz, $teacher, $owner] = $this->resolve($request, $args);
        $this->forbidUnless($owner, $request);
        return [$attempt, $quiz];
    }

    /** Pemilik atau guru/admin kelas. @return array{0:array,1:array,2:bool} [attempt, kuis, sebagai guru] */
    private function viewer(Request $request, array $args): array
    {
        [$attempt, $quiz, $teacher, $owner] = $this->resolve($request, $args);
        $this->forbidUnless($owner || $teacher, $request);
        return [$attempt, $quiz, $teacher && !$owner];
    }

    /** @return array{0:array,1:array,2:bool,3:bool} */
    private function resolve(Request $request, array $args): array
    {
        $attempt = $this->attempts->find((int) $args['aid']);
        $this->notFoundUnless($attempt, $request);
        $quiz = $this->quizzes->find((int) $attempt['quiz_id']);
        $this->notFoundUnless($quiz, $request);
        $user = $this->user($request);
        $owner = (int) $attempt['user_id'] === (int) $user['id'];
        $teacher = !$owner && in_array($this->access->roleIn($user, (int) $quiz['course_id']), ['admin', 'teacher'], true);
        return [$attempt, $quiz, $teacher, $owner];
    }

    private function closeIfExpired(array $attempt): void
    {
        if ($attempt['status'] === 'in_progress' && $this->service->expired($attempt)) {
            $this->service->submit((int) $attempt['id'], (int) $attempt['user_id']);
        }
    }

    /** Nomor soal untuk ditampilkan (deskripsi tidak bernomor). @return array<int,string> slot => nomor */
    private function numbers(array $layout): array
    {
        $out = [];
        $i = 0;
        foreach ($layout as $s) {
            $out[(int) $s['slot']] = $s['qtype'] === 'description' ? 'i' : (string) ++$i;
        }
        return $out;
    }

    private function neighbour(array $pages, int $page, int $dir): ?int
    {
        $i = array_search($page, $pages, true);
        return $pages[$i + $dir] ?? null;
    }
}
