<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Course\SectionRepository;
use App\Domain\Quiz\QuizRepository;
use App\Domain\Quiz\QuizService;
use App\Domain\Quiz\QuizSettings;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Membuat, mengubah, dan menghapus kuis (guru/admin kelas). */
final class QuizAdminController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private SectionRepository $sections,
        private QuizRepository $quizzes,
        private QuizService $service,
        private SessionStore $session,
        private Audit $audit,
    ) {
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        [$course, $section] = $this->section($request, $args);
        return $this->form($response, $course, $section, null, self::defaults());
    }

    public function store(Request $request, Response $response, array $args): Response
    {
        [$course, $section] = $this->section($request, $args);
        $in = $this->input($request);
        $r = QuizSettings::fromForm($in, self::tz());
        if ($r['errors'] !== []) {
            return $this->form($response, $course, $section, null, self::echo($in), $r['errors'], 422);
        }
        $userId = (int) $this->user($request)['id'];
        $id = $this->service->create((int) $course['id'], (int) $section['id'], $r['settings'], !empty($in['visible']), $userId);
        $this->audit->log($userId, 'quiz.create', 'quiz', $id, ['course_id' => (int) $course['id']]);
        $this->session->flash('success', 'Kuis dibuat. Sekarang tambahkan soal.');
        return $this->redirect($response, "/kelas/{$course['id']}/kuis/$id/soal");
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->quiz($request, $args);
        $f = QuizSettings::toForm($quiz, self::tz()) + ['visible' => $quiz['visible']];
        return $this->form($response, $course, null, $quiz, $f);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->quiz($request, $args);
        $in = $this->input($request);
        $r = QuizSettings::fromForm($in, self::tz());
        if ($r['errors'] !== []) {
            return $this->form($response, $course, null, $quiz, self::echo($in) + ['has_password' => !empty($quiz['password_hash'])], $r['errors'], 422);
        }
        $this->service->update((int) $quiz['id'], $r['settings'], !empty($in['visible']));
        $this->audit->log((int) $this->user($request)['id'], 'quiz.update', 'quiz', (int) $quiz['id'], ['course_id' => (int) $course['id']]);
        $this->session->flash('success', 'Pengaturan kuis disimpan.');
        return $this->redirect($response, "/kelas/{$course['id']}/kuis/{$quiz['id']}");
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->quiz($request, $args);
        $this->service->delete((int) $quiz['id']);
        $this->audit->log((int) $this->user($request)['id'], 'quiz.delete', 'quiz', (int) $quiz['id'], ['course_id' => (int) $course['id'], 'title' => $quiz['title']]);
        $this->session->flash('success', sprintf('Kuis "%s" dihapus beserta semua hasilnya.', $quiz['title']));
        return $this->redirect($response, "/kelas/{$course['id']}");
    }

    // ------------------------------------------------------------------

    private static function tz(): \DateTimeZone
    {
        return new \DateTimeZone(date_default_timezone_get());
    }

    private static function defaults(): array
    {
        return [
            'title' => '', 'intro' => '', 'time_open' => '', 'time_close' => '', 'time_limit_min' => '0', 'attempts_allowed' => '1',
            'grade_method' => 'highest', 'shuffle_questions' => false, 'shuffle_answers' => true, 'questions_per_page' => '1', 'max_grade' => '100',
            'ip_subnets' => '', 'tab_policy' => 'log', 'tab_limit' => '3', 'review' => QuizSettings::DEFAULT_REVIEW, 'has_password' => false, 'visible' => true,
        ];
    }

    /** Nilai form yang dikirim, untuk ditampilkan ulang saat ada kesalahan. */
    private static function echo(array $in): array
    {
        $f = self::defaults();
        foreach ($f as $k => $v) {
            if (is_bool($v)) {
                $f[$k] = !empty($in[$k]);
            } elseif ($k === 'review') {
                $f[$k] = [];
                foreach (QuizSettings::DEFAULT_REVIEW as $when => $keys) {
                    foreach ($keys as $key => $_) {
                        $f[$k][$when][$key] = !empty($in['review'][$when][$key]);
                    }
                }
            } elseif (isset($in[$k]) && is_scalar($in[$k])) {
                $f[$k] = (string) $in[$k];
            }
        }
        return $f;
    }

    private function form(Response $response, array $course, ?array $section, ?array $quiz, array $f, array $errors = [], int $status = 200): Response
    {
        return $this->view->render($response, 'quiz/form.twig', [
            'course' => $course, 'section' => $section, 'quiz' => $quiz, 'f' => $f, 'errors' => $errors,
            'methods' => QuizSettings::GRADE_METHODS, 'policies' => QuizSettings::TAB_POLICIES, 'tab' => 'settings',
        ], $status);
    }

    /** @return array{0:array,1:array} */
    private function section(Request $request, array $args): array
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $section = $this->sections->findInCourse((int) $course['id'], (int) $args['sid']);
        $this->notFoundUnless($section, $request);
        return [$course, $section];
    }

    /** @return array{0:array,1:array} */
    private function quiz(Request $request, array $args): array
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $quiz = $this->quizzes->findInCourse((int) $course['id'], (int) $args['qid']);
        $this->notFoundUnless($quiz, $request);
        return [$course, $quiz];
    }
}
