<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Job\JobRepository;
use App\Domain\Question\CategoryRepository;
use App\Http\CourseGuard;
use App\Http\View;
use App\Infra\Config;
use App\Infra\Queue;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Unggah Moodle XML ke bank soal kelas. File hanya dicek sekilas di sini; validasi penuh
 * (XML rusak, DOCTYPE, struktur) dan impor dijalankan worker lewat job import_questions.
 */
final class QuestionImportController extends Controller
{
    private const TYPE = 'import_questions';

    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private CategoryRepository $categories,
        private JobRepository $jobs,
        private Queue $queue,
        private Config $config,
    ) {
    }

    public function form(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $categoryId = (int) ($request->getQueryParams()['kategori'] ?? 0);
        return $this->page($response, $course, $categoryId);
    }

    public function upload(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $categoryId = (int) $this->str($this->input($request), 'category_id');
        $this->notFoundUnless($this->categories->findInCourse((int) $course['id'], $categoryId), $request);
        $file = $request->getUploadedFiles()['file'] ?? null;
        $error = $this->check($file);
        if ($error !== null) {
            return $this->page($response, $course, $categoryId, $error, 422);
        }
        $dir = $this->config->path((string) $this->config->get('STORAGE_PATH', 'storage/app')) . '/imports';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $path = $dir . '/' . bin2hex(random_bytes(16)) . '.xml';
        $file->moveTo($path);
        $jobId = $this->jobs->create(self::TYPE, (int) $this->user($request)['id'], [
            'path' => $path,
            'course_id' => (int) $course['id'],
            'category_id' => $categoryId,
            'original_name' => mb_substr((string) $file->getClientFilename(), 0, 200),
        ]);
        $this->queue->push(self::TYPE, ['job_id' => $jobId, 'path' => $path, 'course_id' => (int) $course['id'], 'category_id' => $categoryId]);
        return $this->redirect($response, "/kelas/{$course['id']}/bank-soal/impor/$jobId");
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $job = $this->jobs->find((int) $args['jid']);
        $this->notFoundUnless($job && $job['type'] === self::TYPE && (int) ($job['payload']['course_id'] ?? 0) === (int) $course['id'], $request);
        $template = $request->hasHeader('HX-Request') ? 'question/_import_report.twig' : 'question/import_status.twig';
        return $this->view->render($response, $template, ['course' => $course, 'job' => $job]);
    }

    // ------------------------------------------------------------------

    private function page(Response $response, array $course, int $categoryId, ?string $error = null, int $status = 200): Response
    {
        return $this->view->render($response, 'question/import.twig', [
            'course' => $course,
            'tree' => $this->categories->tree((int) $course['id']),
            'categoryId' => $categoryId,
            'jobs' => $this->jobs->recentForCourse(self::TYPE, (int) $course['id']),
            'error' => $error,
            'maxLabel' => $this->maxMb() . ' MB',
        ], $status);
    }

    private function maxMb(): int
    {
        return max(1, $this->config->int('UPLOAD_MAX_MB', 50));
    }

    private function check(?UploadedFileInterface $file): ?string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return 'Pilih file Moodle XML terlebih dahulu.';
        }
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) $file->getSize() > $this->maxMb() * 1024 * 1024) {
            return 'File terlalu besar (maksimal ' . $this->maxMb() . ' MB).';
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return 'Unggahan gagal. Coba lagi.';
        }
        $ext = strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION));
        $head = (string) $file->getStream()->read(4096);
        $file->getStream()->rewind();
        $start = ltrim((string) preg_replace('/^\xEF\xBB\xBF/', '', $head));
        if ($ext !== 'xml' || !str_starts_with($start, '<') || str_contains($head, "\0")) {
            return 'File harus berupa Moodle XML (.xml). Di Moodle: Bank soal → Ekspor → format Moodle XML.';
        }
        return null;
    }
}
