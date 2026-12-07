<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\Moodle\QuestionExporter;
use App\Domain\Question\QuestionRepository;
use App\Domain\Question\QuestionService;
use App\Domain\Question\QuestionTypes;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use App\Infra\Db;
use App\Infra\Storage\Storage;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;

/** Bank soal per kelas: kategori, daftar soal, aksi massal, ekspor, file soal. Hanya guru/admin kelas. */
final class QuestionBankController extends Controller
{
    /** File soal yang aman ditampilkan inline; selain ini selalu diunduh. */
    private const INLINE = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'];
    private const FILE_CSP = "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox";

    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private CategoryRepository $categories,
        private QuestionRepository $questions,
        private QuestionService $service,
        private QuestionExporter $exporter,
        private Storage $storage,
        private SessionStore $session,
        private Audit $audit,
        private Db $db,
    ) {
    }

    public function index(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $courseId = (int) $course['id'];
        $q = $request->getQueryParams();
        $tree = $this->categories->tree($courseId);
        $categoryId = isset($q['kategori']) ? (int) $q['kategori'] : (int) $tree[0]['id'];
        $category = $this->categories->findInCourse($courseId, $categoryId);
        $this->notFoundUnless($category, $request);
        $filter = ['category_id' => $categoryId, 'sub' => !empty($q['sub']), 'q' => is_string($q['q'] ?? null) ? trim($q['q']) : ''];
        return $this->view->render($response, 'question/bank.twig', [
            'course' => $course,
            'tree' => $tree,
            'category' => $category,
            'filter' => $filter,
            'result' => $this->questions->paginate($courseId, $filter, (int) ($q['page'] ?? 1)),
            'query' => ['kategori' => $categoryId, 'sub' => $filter['sub'] ? 1 : 0, 'q' => $filter['q']],
            'types' => QuestionTypes::names(),
        ]);
    }

    public function categoryStore(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $in = $this->input($request);
        $parent = (int) $this->str($in, 'parent_id');
        try {
            $id = $this->categories->create((int) $course['id'], $parent ?: null, $this->str($in, 'name'), $this->str($in, 'info'));
            $this->session->flash('success', 'Kategori ditambahkan.');
            return $this->redirect($response, $this->bank($course, $id));
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
            return $this->redirect($response, $this->bank($course, $parent ?: null));
        }
    }

    public function categoryUpdate(Request $request, Response $response, array $args): Response
    {
        [$course, $cat] = $this->category($request, $args);
        $in = $this->input($request);
        $parent = (int) $this->str($in, 'parent_id');
        try {
            $this->categories->update((int) $cat['id'], $this->str($in, 'name'), $this->str($in, 'info'), $parent ?: null);
            $this->session->flash('success', 'Kategori disimpan.');
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
        }
        return $this->redirect($response, $this->bank($course, (int) $cat['id']));
    }

    public function categoryDelete(Request $request, Response $response, array $args): Response
    {
        [$course, $cat] = $this->category($request, $args);
        try {
            $this->categories->delete((int) $cat['id']);
            $this->session->flash('success', sprintf('Kategori "%s" dihapus; soal dan subkategorinya dipindah ke kategori induk.', $cat['name']));
            return $this->redirect($response, $this->bank($course, (int) $cat['parent_id']));
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
            return $this->redirect($response, $this->bank($course, (int) $cat['id']));
        }
    }

    public function moveMany(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $in = $this->input($request);
        $target = (int) $this->str($in, 'target');
        try {
            $n = $this->service->move((int) $course['id'], $this->ids($in), $target);
            $this->session->flash('success', "$n soal dipindah.");
            return $this->redirect($response, $this->bank($course, $target));
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
            return $this->redirect($response, $this->back($request, $course));
        }
    }

    public function deleteMany(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        try {
            $r = $this->service->remove((int) $course['id'], $this->ids($this->input($request)));
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
            return $this->redirect($response, $this->back($request, $course));
        }
        if ($r['deleted'] + $r['hidden'] > 0) {
            $this->audit->log((int) $this->user($request)['id'], 'question.delete', 'course', (int) $course['id'], ['count' => $r['deleted'], 'hidden' => $r['hidden']]);
        }
        $this->session->flash('success', "{$r['deleted']} soal dihapus." . ($r['hidden'] > 0 ? " {$r['hidden']} soal sudah pernah dikerjakan siswa sehingga disembunyikan, bukan dihapus." : ''));
        return $this->redirect($response, $this->back($request, $course));
    }

    public function export(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $q = $request->getQueryParams();
        $categoryId = (int) ($q['kategori'] ?? 0);
        $this->notFoundUnless($this->categories->findInCourse((int) $course['id'], $categoryId), $request);
        // php://temp berpindah ke file sementara setelah 2 MB: memori tetap kecil untuk bank besar.
        $out = fopen('php://temp/maxmemory:2097152', 'w+b');
        $n = $this->exporter->export((int) $course['id'], $categoryId, !empty($q['sub']), $out);
        rewind($out);
        $this->audit->log((int) $this->user($request)['id'], 'export.questions', 'course', (int) $course['id'], ['category_id' => $categoryId, 'count' => $n]);
        $name = sprintf('bank-soal-%s-%s.xml', preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $course['code']), date('Ymd-His'));
        return $response
            ->withBody(new Stream($out))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    public function file(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $versionId = (int) $args['vid'];
        $owned = $this->db->value(
            'SELECT 1 FROM question_versions v JOIN questions q ON q.id = v.question_id
             JOIN question_categories c ON c.id = q.category_id WHERE v.id = ? AND c.course_id = ?',
            [$versionId, (int) $course['id']]
        );
        $this->notFoundUnless($owned, $request);
        $file = $this->questions->fileFor($versionId, (string) $args['area'], (string) $args['file']);
        $this->notFoundUnless($file, $request);
        $inline = in_array($file['mime'], self::INLINE, true);
        return $this->storage->serve($response, $file['storage_key'], $inline ? $file['mime'] : 'application/octet-stream',
            $inline ? null : basename((string) $args['file']), '/_files/', [
                'Content-Security-Policy' => self::FILE_CSP,
                // Isi sebuah versi tidak pernah berubah.
                'Cache-Control' => 'private, max-age=86400',
            ]);
    }

    // ------------------------------------------------------------------

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function category(Request $request, array $args): array
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $cat = $this->categories->findInCourse((int) $course['id'], (int) $args['cid']);
        $this->notFoundUnless($cat, $request);
        return [$course, $cat];
    }

    private function bank(array $course, ?int $categoryId): string
    {
        return "/kelas/{$course['id']}/bank-soal" . ($categoryId ? "?kategori=$categoryId" : '');
    }

    /** Kembali ke halaman bank yang sama (filter dipertahankan) bila aman. */
    private function back(Request $request, array $course): string
    {
        $return = $this->str($this->input($request), 'return');
        $prefix = "/kelas/{$course['id']}/bank-soal";
        return $return !== '' && str_starts_with($return, $prefix) && !str_contains($return, '//') ? $return : $prefix;
    }

    /** @return list<int> */
    private function ids(array $in): array
    {
        $ids = $in['ids'] ?? [];
        return is_array($ids) ? array_values(array_filter(array_map('intval', $ids), fn ($i) => $i > 0)) : [];
    }
}
