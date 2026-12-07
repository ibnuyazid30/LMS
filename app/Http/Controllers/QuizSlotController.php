<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\QuestionRepository;
use App\Domain\Question\QuestionTypes;
use App\Domain\Quiz\QuizRepository;
use App\Domain\Quiz\QuizService;
use App\Domain\Quiz\SlotService;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use App\Http\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Susunan soal kuis: tambah dari bank, tambah acak, urutkan, ubah bobot, hapus. */
final class QuizSlotController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private QuizRepository $quizzes,
        private QuizService $quizService,
        private SlotService $slots,
        private CategoryRepository $categories,
        private QuestionRepository $questions,
        private SessionStore $session,
    ) {
    }

    public function index(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        $q = $request->getQueryParams();
        $tree = $this->categories->tree((int) $course['id']);
        $categoryId = isset($q['kategori']) ? (int) $q['kategori'] : (int) $tree[0]['id'];
        $this->notFoundUnless($this->categories->findInCourse((int) $course['id'], $categoryId), $request);
        $filter = ['category_id' => $categoryId, 'sub' => !empty($q['sub']), 'q' => is_string($q['q'] ?? null) ? trim($q['q']) : ''];
        $slots = $this->quizzes->slots((int) $quiz['id']);
        return $this->view->render($response, 'quiz/slots.twig', [
            'course' => $course, 'quiz' => $quiz, 'tab' => 'slots',
            'slots' => $slots,
            'total' => array_sum(array_map(fn ($s) => (float) $s['maxmark'], $slots)),
            'used' => array_map('intval', array_filter(array_column($slots, 'question_id'))),
            'locked' => $this->quizService->hasAttempts((int) $quiz['id']),
            'tree' => $tree,
            'filter' => $filter,
            'result' => $this->questions->paginate((int) $course['id'], $filter, (int) ($q['page'] ?? 1)),
            'query' => ['kategori' => $categoryId, 'sub' => $filter['sub'] ? 1 : 0, 'q' => $filter['q']],
            'types' => QuestionTypes::names(),
        ]);
    }

    public function add(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        $ids = $this->input($request)['ids'] ?? [];
        return $this->run($response, $course, $quiz, function () use ($quiz, $ids) {
            $n = $this->slots->addQuestions((int) $quiz['id'], is_array($ids) ? array_map('intval', $ids) : []);
            return $n > 0 ? "$n soal ditambahkan." : 'Tidak ada soal baru yang ditambahkan.';
        });
    }

    public function random(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        $in = $this->input($request);
        return $this->run($response, $course, $quiz, function () use ($quiz, $in) {
            $mark = self::number($this->str($in, 'maxmark', '1')) ?? throw new \DomainException('Bobot soal harus berupa angka.');
            $n = $this->slots->addRandom((int) $quiz['id'], (int) $this->str($in, 'category_id'), !empty($in['sub']), (int) $this->str($in, 'count', '1'), $mark);
            return "$n soal acak ditambahkan.";
        });
    }

    public function reorder(Request $request, Response $response, array $args): Response
    {
        [, $quiz] = $this->load($request, $args);
        $ids = $this->input($request)['ids'] ?? [];
        try {
            $this->slots->reorder((int) $quiz['id'], is_array($ids) ? array_map('intval', $ids) : []);
            return $this->json($response, ['ok' => true]);
        } catch (\DomainException $e) {
            return $this->json($response, ['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function maxmark(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        $mark = self::number($this->str($this->input($request), 'maxmark'));
        return $this->run($response, $course, $quiz, function () use ($quiz, $args, $mark) {
            $this->slots->setMaxmark((int) $quiz['id'], (int) $args['slid'], $mark ?? throw new \DomainException('Bobot soal harus berupa angka.'));
            return 'Bobot soal disimpan.';
        });
    }

    public function remove(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        return $this->run($response, $course, $quiz, function () use ($quiz, $args) {
            $this->slots->remove((int) $quiz['id'], (int) $args['slid']);
            return 'Soal dikeluarkan dari kuis.';
        });
    }

    // ------------------------------------------------------------------

    private function run(Response $response, array $course, array $quiz, callable $fn): Response
    {
        try {
            $this->session->flash('success', $fn());
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
        }
        return $this->redirect($response, "/kelas/{$course['id']}/kuis/{$quiz['id']}/soal");
    }

    private static function number(string $s): ?float
    {
        $s = str_replace(',', '.', trim($s));
        return is_numeric($s) ? (float) $s : null;
    }

    /** @return array{0:array,1:array} */
    private function load(Request $request, array $args): array
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $quiz = $this->quizzes->findInCourse((int) $course['id'], (int) $args['qid']);
        $this->notFoundUnless($quiz, $request);
        return [$course, $quiz];
    }
}
