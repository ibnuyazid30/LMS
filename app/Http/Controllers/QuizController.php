<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Quiz\AccessRules;
use App\Domain\Quiz\AttemptRepository;
use App\Domain\Quiz\AttemptService;
use App\Domain\Quiz\QuizRepository;
use App\Domain\Quiz\QuizSettings;
use App\Domain\Quiz\ReviewPolicy;
use App\Domain\User\PasswordHasher;
use App\Http\CourseGuard;
use App\Http\View;
use App\Infra\Clock;
use App\Infra\Db;
use App\Infra\RateLimiter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Halaman kuis (info, riwayat attempt siswa) dan tombol mulai. */
final class QuizController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private QuizRepository $quizzes,
        private AttemptRepository $attempts,
        private AttemptService $service,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        private Clock $clock,
        private Db $db,
    ) {
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        [$course, $role, $quiz] = $this->load($request, $args);
        return $this->page($request, $response, $course, $role, $quiz);
    }

    public function start(Request $request, Response $response, array $args): Response
    {
        [$course, $role, $quiz] = $this->load($request, $args);
        // Guru/admin tidak mengerjakan kuis agar hasil & statistik hanya berisi siswa.
        $this->forbidUnless($role === 'student', $request);
        $userId = (int) $this->user($request)['id'];
        $passwordOk = false;
        if ($quiz['password_hash']) {
            $key = "quizpw:$userId:{$quiz['id']}";
            if (!$this->limiter->attempt($key, 10, 300)) {
                return $this->page($request, $response, $course, $role, $quiz, 'Terlalu banyak percobaan kata sandi. Coba lagi beberapa menit lagi.', 429);
            }
            $passwordOk = $this->hasher->verify($this->str($this->input($request), 'password'), (string) $quiz['password_hash']);
        }
        try {
            $id = $this->service->start((int) $quiz['id'], $userId, (string) $request->getAttribute('ip', ''), $passwordOk);
        } catch (\DomainException $e) {
            return $this->page($request, $response, $course, $role, $quiz, $e->getMessage(), 422);
        }
        return $this->redirect($response, "/attempt/$id");
    }

    // ------------------------------------------------------------------

    /** @return array{0:array,1:string,2:array} */
    private function load(Request $request, array $args): array
    {
        [$course, $role] = $this->guard->view($request, (int) $args['id']);
        $quiz = $this->quizzes->findInCourse((int) $course['id'], (int) $args['qid']);
        $this->notFoundUnless($quiz && ($quiz['visible'] || $role !== 'student'), $request);
        return [$course, $role, $quiz];
    }

    private function page(Request $request, Response $response, array $course, string $role, array $quiz, ?string $error = null, int $status = 200): Response
    {
        $userId = (int) $this->user($request)['id'];
        $now = $this->clock->now();
        $student = $role === 'student';
        $mine = $student ? $this->attempts->forUser((int) $quiz['id'], $userId) : [];
        $open = null;
        $rows = [];
        $showGrade = false;
        foreach ($mine as $a) {
            if ($a['status'] === 'in_progress') {
                $open = $a;
            }
            $policy = ReviewPolicy::forStudent($quiz, $a, $now);
            $showGrade = $showGrade || $policy['marks'];
            $rows[] = [
                'a' => $a,
                'policy' => $policy,
                'grade' => $a['status'] === 'graded' && $policy['marks'] && (float) $a['max_sumgrades'] > 0
                    ? max(0, (float) $a['sumgrades']) / (float) $a['max_sumgrades'] * (float) $quiz['max_grade'] : null,
            ];
        }
        $denied = null;
        if ($student && $open === null) {
            // Kata sandi dicek saat mulai, jadi di sini dianggap benar agar tombol tetap tampil.
            $denied = AccessRules::check($quiz, count($mine), (string) $request->getAttribute('ip', ''), true, $now);
        }
        $final = $student && $showGrade ? $this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ? AND user_id = ?', [$quiz['id'], $userId]) : null;
        return $this->view->render($response, 'quiz/view.twig', [
            'course' => $course,
            'quiz' => $quiz,
            'role' => $role,
            'canManage' => in_array($role, ['admin', 'teacher'], true),
            'slotCount' => (int) $this->db->value('SELECT count(*) FROM quiz_slots WHERE quiz_id = ?', [$quiz['id']]),
            'attempts' => $rows,
            'open' => $open,
            'openRemaining' => $open ? $this->service->remaining($open) : null,
            'denied' => $denied,
            'error' => $error,
            'finalGrade' => $final === null ? null : (float) $final,
            'methods' => QuizSettings::GRADE_METHODS,
        ], $status);
    }
}
