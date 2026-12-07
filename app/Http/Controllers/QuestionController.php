<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\QuestionForm;
use App\Domain\Question\QuestionRepository;
use App\Domain\Question\QuestionService;
use App\Domain\Question\QuestionTypes;
use App\Http\CourseGuard;
use App\Http\QuestionPreview;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use App\Infra\Db;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Membuat, mengubah (versi baru), melihat pratinjau, dan menghapus satu soal. */
final class QuestionController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private CategoryRepository $categories,
        private QuestionRepository $questions,
        private QuestionService $service,
        private SessionStore $session,
        private Audit $audit,
        private Db $db,
    ) {
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $qtype = $this->qtype($request);
        $q = $request->getQueryParams();
        $categoryId = isset($q['kategori']) ? (int) $q['kategori'] : $this->categories->ensureDefault((int) $course['id']);
        $this->notFoundUnless($this->categories->findInCourse((int) $course['id'], $categoryId), $request);
        $defaults = QuestionTypes::get($qtype)->defaults();
        return $this->form($response, $course, $qtype, QuestionForm::fromQuestion($defaults, $categoryId), null);
    }

    public function store(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $qtype = $this->qtype($request);
        $in = $this->input($request);
        $categoryId = (int) $this->str($in, 'category_id');
        $this->notFoundUnless($this->categories->findInCourse((int) $course['id'], $categoryId), $request);
        if (!empty($in['more'])) {
            return $this->form($response, $course, $qtype, QuestionForm::pad($qtype, $in, true), null);
        }
        $type = QuestionTypes::get($qtype);
        $q = $type->fromForm($in);
        $errors = $type->validate($q);
        if ($errors !== []) {
            return $this->form($response, $course, $qtype, $in, null, $errors, 422);
        }
        $q['data'] += ['hints' => [], 'tags' => []];
        $id = $this->service->create($categoryId, $q, (int) $this->user($request)['id']);
        $this->audit->log((int) $this->user($request)['id'], 'question.create', 'question', $id, ['course_id' => (int) $course['id'], 'qtype' => $qtype]);
        $this->session->flash('success', 'Soal disimpan.');
        return $this->redirect($response, "/kelas/{$course['id']}/bank-soal?kategori=$categoryId");
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        [$course, $row] = $this->load($request, $args);
        $versions = $this->db->all('SELECT id, version, created_at FROM question_versions WHERE question_id = ? ORDER BY version DESC', [$row['id']]);
        $versionId = (int) ($request->getQueryParams()['versi'] ?? 0);
        if ($versionId > 0) {
            $this->notFoundUnless(in_array($versionId, array_map('intval', array_column($versions, 'id')), true), $request);
        }
        $q = $this->service->load((int) $row['id'], $versionId ?: null);
        $base = "/kelas/{$course['id']}/bank-soal/file/{$q['version_id']}/";
        $url = fn (string $area, string $name) => $base . rawurlencode($area) . '/' . implode('/', array_map('rawurlencode', explode('/', $name)));
        return $this->view->render($response, 'question/preview.twig', [
            'course' => $course,
            'q' => $q,
            'p' => QuestionPreview::build($q, $url),
            'types' => QuestionTypes::names(),
            'versions' => $versions,
            'category' => $this->categories->findInCourse((int) $course['id'], (int) $row['category_id']),
        ]);
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        [$course, $row] = $this->load($request, $args);
        $q = $this->service->load((int) $row['id']);
        return $this->form($response, $course, $q['qtype'], QuestionForm::fromQuestion($q, (int) $row['category_id']), $q);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        [$course, $row] = $this->load($request, $args);
        $old = $this->service->load((int) $row['id']);
        $qtype = $old['qtype'];
        $in = $this->input($request);
        $categoryId = (int) $this->str($in, 'category_id');
        $this->notFoundUnless($this->categories->findInCourse((int) $course['id'], $categoryId), $request);
        if (!empty($in['more'])) {
            return $this->form($response, $course, $qtype, QuestionForm::pad($qtype, $in, true), $old);
        }
        $type = QuestionTypes::get($qtype);
        $q = $type->fromForm($in);
        $errors = $type->validate($q);
        if ($errors !== []) {
            return $this->form($response, $course, $qtype, $in, $old, $errors, 422);
        }
        // Form tidak mengubah petunjuk, tag, status sembunyi, dan file: bawa dari versi sebelumnya.
        $q['data']['hints'] = $old['data']['hints'] ?? [];
        $q['data']['tags'] = $old['data']['tags'] ?? [];
        $q['hidden'] = $old['hidden'];
        $userId = (int) $this->user($request)['id'];
        $this->service->update((int) $row['id'], $q, $userId, array_map(fn ($f) => ['area' => $f['area'], 'name' => $f['name']], $old['files']));
        if ($categoryId !== (int) $row['category_id']) {
            $this->service->move((int) $course['id'], [(int) $row['id']], $categoryId);
        }
        $this->audit->log($userId, 'question.update', 'question', (int) $row['id'], ['course_id' => (int) $course['id']]);
        $this->session->flash('success', 'Perubahan disimpan sebagai versi baru.');
        return $this->redirect($response, "/kelas/{$course['id']}/bank-soal/soal/{$row['id']}");
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        [$course, $row] = $this->load($request, $args);
        try {
            $r = $this->service->remove((int) $course['id'], [(int) $row['id']]);
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
            return $this->redirect($response, "/kelas/{$course['id']}/bank-soal/soal/{$row['id']}");
        }
        $this->audit->log((int) $this->user($request)['id'], 'question.delete', 'question', (int) $row['id'], ['course_id' => (int) $course['id']] + $r);
        $this->session->flash('success', $r['hidden'] > 0
            ? 'Soal sudah pernah dikerjakan siswa, jadi disembunyikan (tidak dihapus) agar riwayat nilai tetap utuh.'
            : 'Soal dihapus.');
        return $this->redirect($response, "/kelas/{$course['id']}/bank-soal?kategori={$row['category_id']}");
    }

    // ------------------------------------------------------------------

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} [kelas, baris soal] */
    private function load(Request $request, array $args): array
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $row = $this->questions->findInCourse((int) $course['id'], (int) $args['qid']);
        $this->notFoundUnless($row, $request);
        return [$course, $row];
    }

    private function qtype(Request $request): string
    {
        $t = (string) ($request->getQueryParams()['tipe'] ?? '');
        $this->notFoundUnless(QuestionTypes::has($t), $request);
        return $t;
    }

    /** @param array<string,mixed>|null $existing soal yang sedang diubah */
    private function form(Response $response, array $course, string $qtype, array $form, ?array $existing, array $errors = [], int $status = 200): Response
    {
        return $this->view->render($response, 'question/form.twig', [
            'course' => $course,
            'qtype' => $qtype,
            'typeLabel' => QuestionTypes::get($qtype)->label(),
            'f' => QuestionForm::pad($qtype, $form),
            'existing' => $existing,
            'errors' => $errors,
            'tree' => $this->categories->tree((int) $course['id']),
            'hasRows' => QuestionForm::hasRows($qtype),
            'fractions' => \App\Domain\Question\Fraction::CHOICES,
        ], $status);
    }
}
