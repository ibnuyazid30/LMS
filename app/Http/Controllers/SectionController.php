<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Course\SectionRepository;
use App\Domain\Material\MaterialService;
use App\Domain\Quiz\QuizService;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SectionController extends Controller
{
    public function __construct(
        private CourseGuard $guard,
        private SectionRepository $sections,
        private SessionStore $session,
        private MaterialService $materials,
        private QuizService $quizzes,
    ) {
    }

    public function store(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $in = $this->input($request);
        $title = mb_substr($this->str($in, 'title'), 0, 200);
        if ($title === '') {
            $this->session->flash('error', 'Judul topik wajib diisi.');
        } else {
            $this->sections->create((int) $course['id'], $title, $this->str($in, 'summary'));
            $this->session->flash('success', 'Topik ditambahkan.');
        }
        return $this->redirect($response, "/kelas/{$course['id']}");
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $section = $this->sections->findInCourse((int) $course['id'], (int) $args['sid']);
        $this->notFoundUnless($section, $request);
        $in = $this->input($request);
        $title = mb_substr($this->str($in, 'title'), 0, 200);
        if ($title === '') {
            $this->session->flash('error', 'Judul topik wajib diisi.');
        } else {
            $this->sections->update((int) $section['id'], $title, $this->str($in, 'summary'), !empty($in['visible']));
            $this->session->flash('success', 'Topik disimpan.');
        }
        return $this->redirect($response, "/kelas/{$course['id']}");
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $section = $this->sections->findInCourse((int) $course['id'], (int) $args['sid']);
        $this->notFoundUnless($section, $request);
        $this->materials->deleteForSection((int) $section['id']);
        $this->quizzes->deleteForSection((int) $section['id']);
        $this->sections->delete((int) $section['id']);
        $this->session->flash('success', 'Topik dihapus.');
        return $this->redirect($response, "/kelas/{$course['id']}");
    }

    public function reorder(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $ids = $this->input($request)['ids'] ?? [];
        try {
            $this->sections->reorder((int) $course['id'], is_array($ids) ? array_map('intval', $ids) : []);
        } catch (\DomainException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 422);
        }
        return $response->withStatus(204);
    }
}
