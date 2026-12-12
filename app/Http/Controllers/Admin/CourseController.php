<?php
declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Course\CourseRepository;
use App\Domain\Material\MaterialService;
use App\Domain\Question\QuestionService;
use App\Http\Controllers\Controller;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CourseController extends Controller
{
    public function __construct(
        private View $view,
        private CourseRepository $courses,
        private SessionStore $session,
        private Audit $audit,
        private MaterialService $materials,
        private QuestionService $questions,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $filter = ['q' => trim((string) ($q['q'] ?? ''))];
        return $this->view->render($response, 'admin/courses/index.twig', [
            'result' => $this->courses->paginate($filter, (int) ($q['page'] ?? 1)),
            'filter' => $filter,
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/courses/form.twig', ['item' => []]);
    }

    public function store(Request $request, Response $response): Response
    {
        $in = array_map(fn ($v) => is_string($v) ? trim($v) : '', $this->input($request));
        $errors = CourseRepository::validate($in);
        if (!isset($errors['code']) && $this->courses->codeExists($in['code'])) {
            $errors['code'] = 'Kode kelas sudah dipakai.';
        }
        if ($errors) {
            return $this->view->render($response, 'admin/courses/form.twig', ['item' => $in, 'errors' => $errors], 422);
        }
        $id = $this->courses->create($in);
        $this->audit->log((int) $this->user($request)['id'], 'course.create', 'course', $id, ['code' => $in['code']]);
        $this->session->flash('success', 'Kelas dibuat. Tambahkan guru dan siswa.');
        return $this->redirect($response, "/kelas/$id/anggota");
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $item = $this->courses->find((int) $args['id']);
        $this->notFoundUnless($item, $request);
        return $this->view->render($response, 'admin/courses/form.twig', ['item' => $item]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $this->notFoundUnless($this->courses->find($id), $request);
        $in = array_map(fn ($v) => is_string($v) ? trim($v) : '', $this->input($request));
        $errors = CourseRepository::validate($in);
        if (!isset($errors['code']) && $this->courses->codeExists($in['code'], $id)) {
            $errors['code'] = 'Kode kelas sudah dipakai.';
        }
        if ($errors) {
            return $this->view->render($response, 'admin/courses/form.twig', ['item' => $in + ['id' => $id], 'errors' => $errors], 422);
        }
        $this->courses->update($id, $in);
        $this->session->flash('success', 'Kelas disimpan.');
        return $this->redirect($response, '/admin/kelas');
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $item = $this->courses->find((int) $args['id']);
        $this->notFoundUnless($item, $request);
        $this->materials->deleteForCourse((int) $item['id']);
        $this->questions->deleteForCourse((int) $item['id']);
        $this->courses->delete((int) $item['id']);
        $this->audit->log((int) $this->user($request)['id'], 'course.delete', 'course', (int) $item['id'], [
            'code' => $item['code'], 'name' => $item['name'],
        ]);
        $this->session->flash('success', sprintf('Kelas %s dihapus.', $item['name']));
        return $this->redirect($response, '/admin/kelas');
    }
}
