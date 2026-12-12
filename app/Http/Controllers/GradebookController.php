<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Quiz\Gradebook;
use App\Domain\Quiz\QuizRepository;
use App\Domain\Quiz\QuizStatistics;
use App\Http\CourseGuard;
use App\Http\View;
use App\Infra\Audit;
use App\Infra\Clock;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;

/** Buku nilai kelas (guru: semua siswa, siswa: nilai sendiri), ekspor, dan statistik butir kuis. */
final class GradebookController extends Controller
{
    private const MIME = [
        'csv' => 'text/csv; charset=utf-8',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private Gradebook $gradebook,
        private QuizRepository $quizzes,
        private QuizStatistics $statistics,
        private Audit $audit,
        private Clock $clock,
    ) {
    }

    public function index(Request $request, Response $response, array $args): Response
    {
        [$course, $role] = $this->guard->view($request, (int) $args['id']);
        if (in_array($role, ['admin', 'teacher'], true)) {
            return $this->view->render($response, 'gradebook/teacher.twig', [
                'course' => $course,
                'book' => $this->gradebook->forCourse((int) $course['id']),
            ]);
        }
        return $this->view->render($response, 'gradebook/student.twig', [
            'course' => $course,
            'items' => $this->gradebook->forStudent((int) $course['id'], (int) $this->user($request)['id'], $this->clock->now()),
            'final' => $this->gradebook->studentFinal((int) $course['id'], (int) $this->user($request)['id']),
        ]);
    }

    public function export(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $format = (string) ($request->getQueryParams()['format'] ?? 'xlsx');
        $this->notFoundUnless(isset(self::MIME[$format]), $request);
        $out = fopen('php://temp/maxmemory:2097152', 'w+b');
        $n = $this->gradebook->export((int) $course['id'], $format, $out);
        rewind($out);
        $this->audit->log((int) $this->user($request)['id'], 'gradebook.export', 'course', (int) $course['id'], ['format' => $format, 'students' => $n]);
        $name = sprintf('nilai-%s-%s.%s', preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $course['code']), date('Ymd-His'), $format);
        return $response
            ->withBody(new Stream($out))
            ->withHeader('Content-Type', self::MIME[$format])
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    public function statistics(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $quiz = $this->quizzes->findInCourse((int) $course['id'], (int) $args['qid']);
        $this->notFoundUnless($quiz, $request);
        $slots = [];
        foreach ($this->quizzes->slots((int) $quiz['id']) as $i => $s) {
            $slots[$i + 1] = $s;
        }
        return $this->view->render($response, 'quiz/statistics.twig', [
            'course' => $course,
            'quiz' => $quiz,
            'tab' => 'stats',
            'stats' => $this->statistics->forQuiz((int) $quiz['id']),
            'slots' => $slots,
        ]);
    }
}
