<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Course\SectionRepository;
use App\Domain\Material\ContentToken;
use App\Domain\Material\MaterialRepository;
use App\Domain\Material\MaterialService;
use App\Domain\Material\UploadValidator;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Storage\Storage;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final class MaterialController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private SectionRepository $sections,
        private MaterialRepository $materials,
        private MaterialService $service,
        private ContentToken $token,
        private Storage $storage,
        private SessionStore $session,
    ) {
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $section = $this->sections->findInCourse((int) $course['id'], (int) $args['sid']);
        $this->notFoundUnless($section, $request);
        return $this->form($response, $course, $section, ['kind' => 'document', 'visible' => true]);
    }

    public function store(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $section = $this->sections->findInCourse((int) $course['id'], (int) $args['sid']);
        $this->notFoundUnless($section, $request);
        $in = $this->input($request);
        $meta = $this->meta($in);
        $kind = match ($this->str($in, 'kind')) {
            'html' => 'html',
            'scorm' => 'scorm',
            default => 'document',
        };
        $file = $this->file($request);
        $errors = $meta['title'] === '' ? ['title' => 'Judul materi wajib diisi.'] : [];
        if ($errors === []) {
            try {
                $file ?? throw new \DomainException('Pilih file untuk diunggah.');
                $uid = (int) $this->user($request)['id'];
                match ($kind) {
                    'html' => $this->service->createHtml((int) $course['id'], (int) $section['id'], $meta, $file, $uid),
                    'scorm' => $this->service->createScorm((int) $course['id'], (int) $section['id'], $meta, $file, $uid),
                    default => $this->service->createDocument((int) $course['id'], (int) $section['id'], $meta, $file, $uid),
                };
                $this->session->flash('success', 'Materi ditambahkan.');
                return $this->redirect($response, "/kelas/{$course['id']}#topik-{$section['id']}");
            } catch (\DomainException $e) {
                $errors['file'] = $e->getMessage();
            }
        }
        return $this->form($response, $course, $section, $meta + ['kind' => $kind], $errors, 422);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        [$course, $m, $canManage] = $this->load($request, $args);
        return $this->view->render($response, 'material/show.twig', [
            'course' => $course,
            'm' => $m,
            'canManage' => $canManage,
            'contentUrl' => $m['kind'] === 'html' ? $this->token->url(basename((string) $m['html_dir']), (string) $m['html_entry']) : null,
        ]);
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        [$course, $m] = $this->loadForManage($request, $args);
        return $this->form($response, $course, null, $m);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        [$course, $m] = $this->loadForManage($request, $args);
        $meta = $this->meta($this->input($request));
        if ($meta['title'] === '') {
            return $this->form($response, $course, null, $meta + $m, ['title' => 'Judul materi wajib diisi.'], 422);
        }
        $file = $this->file($request);
        if ($file !== null) {
            try {
                $this->service->replaceFile((int) $m['id'], $file, (int) $this->user($request)['id']);
            } catch (\DomainException $e) {
                return $this->form($response, $course, null, $meta + $m, ['file' => $e->getMessage()], 422);
            }
        }
        $this->service->update((int) $m['id'], $meta);
        $this->session->flash('success', 'Materi disimpan.');
        return $this->redirect($response, "/kelas/{$course['id']}/materi/{$m['id']}");
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        [$course, $m] = $this->loadForManage($request, $args);
        $this->service->delete((int) $m['id']);
        $this->session->flash('success', 'Materi dihapus.');
        return $this->redirect($response, "/kelas/{$course['id']}");
    }

    public function download(Request $request, Response $response, array $args): Response
    {
        [, $m] = $this->load($request, $args);
        $this->notFoundUnless($m['storage_key'], $request);
        return $this->storage->serve($response, (string) $m['storage_key'], (string) $m['mime'], (string) $m['original_name'], '/_files/', ['Cache-Control' => 'private, no-cache']);
    }

    public function pdf(Request $request, Response $response, array $args): Response
    {
        [, $m] = $this->load($request, $args);
        $this->notFoundUnless($m['preview_key'], $request);
        return $this->storage->serve($response, (string) $m['preview_key'], 'application/pdf', null, '/_files/', ['Cache-Control' => 'private, max-age=3600']);
    }

    // ------------------------------------------------------------------

    /** @return array{0:array<string,mixed>,1:array<string,mixed>,2:bool} */
    private function load(Request $request, array $args): array
    {
        [$course, $role] = $this->guard->view($request, (int) $args['id']);
        $canManage = $role !== 'student';
        $m = $this->materials->findInCourse((int) $course['id'], (int) $args['mid'], $canManage);
        $this->notFoundUnless($m, $request);
        return [$course, $m, $canManage];
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function loadForManage(Request $request, array $args): array
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $m = $this->materials->findInCourse((int) $course['id'], (int) $args['mid'], true);
        $this->notFoundUnless($m, $request);
        return [$course, $m];
    }

    /** @return array{title:string,description:string,visible:bool} */
    private function meta(array $in): array
    {
        return [
            'title' => mb_substr($this->str($in, 'title'), 0, 200),
            'description' => mb_substr($this->str($in, 'description'), 0, 5000),
            'visible' => !empty($in['visible']),
        ];
    }

    private function file(Request $request): ?UploadedFileInterface
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        return $file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE ? $file : null;
    }

    private function form(Response $response, array $course, ?array $section, array $item, array $errors = [], int $status = 200): Response
    {
        return $this->view->render($response, 'material/form.twig', [
            'course' => $course,
            'section' => $section,
            'item' => $item,
            'errors' => $errors,
            'maxLabel' => UploadValidator::maxBytesLabel($this->service->maxBytes()),
        ], $status);
    }
}
