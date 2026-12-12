<?php
declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Job\JobRepository;
use App\Http\Controllers\Controller;
use App\Http\View;
use App\Infra\Config;
use App\Infra\Queue;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final class ImportController extends Controller
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private View $view,
        private JobRepository $jobs,
        private Queue $queue,
        private Config $config,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/import/index.twig', ['jobs' => $this->jobs->recent('import_users')]);
    }

    public function uploadUsers(Request $request, Response $response): Response
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        $error = $this->validateCsv($file);
        if ($error !== null) {
            return $this->view->render($response, 'admin/import/index.twig', [
                'jobs' => $this->jobs->recent('import_users'),
                'error' => $error,
            ], 422);
        }
        $dir = $this->config->path((string) $this->config->get('STORAGE_PATH', 'storage/app')) . '/imports';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $path = $dir . '/' . bin2hex(random_bytes(16)) . '.csv';
        $file->moveTo($path);
        $userId = (int) $this->user($request)['id'];
        $jobId = $this->jobs->create('import_users', $userId, [
            'path' => $path,
            'original_name' => mb_substr((string) $file->getClientFilename(), 0, 200),
        ]);
        $this->queue->push('import_users', ['job_id' => $jobId, 'path' => $path]);
        return $this->redirect($response, "/admin/impor/$jobId");
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $job = $this->jobs->find((int) $args['id']);
        $this->notFoundUnless($job && $job['type'] === 'import_users', $request);
        $template = $request->hasHeader('HX-Request') ? 'admin/import/_status.twig' : 'admin/import/show.twig';
        return $this->view->render($response, $template, ['job' => $job]);
    }

    public function failedCsv(Request $request, Response $response, array $args): Response
    {
        $job = $this->jobs->find((int) $args['id']);
        $this->notFoundUnless($job && $job['type'] === 'import_users', $request);
        $out = fopen('php://temp', 'w+b');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['baris', 'username', 'kesalahan'], ',', '"', '');
        foreach ($job['report']['failed'] ?? [] as $f) {
            fputcsv($out, [$f['line'], $f['username'], implode(' | ', $f['errors'])], ',', '"', '');
        }
        rewind($out);
        $response->getBody()->write((string) stream_get_contents($out));
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="impor-' . $job['id'] . '-gagal.csv"');
    }

    public function sample(Request $request, Response $response): Response
    {
        $response->getBody()->write(
            "nama,username,email,password,peran,kelas,rombel\r\n"
            . "Siti Aminah,siti.aminah,siti@sekolah.sch.id,Awal12345,siswa,,X-IPA-1\r\n"
            . "Budi Santoso,budi.guru,,Guru12345,guru,\"MTK-X-IPA-1;MTK-X-IPA-2\",\r\n"
        );
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="contoh-pengguna.csv"');
    }

    private function validateCsv(?UploadedFileInterface $file): ?string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return 'Pilih file CSV terlebih dahulu.';
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return 'Unggahan gagal. Coba lagi.';
        }
        if ((int) $file->getSize() > self::MAX_BYTES) {
            return 'File terlalu besar (maksimal 10 MB).';
        }
        $ext = strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION));
        $head = (string) $file->getStream()->read(8192);
        $file->getStream()->rewind();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($head) ?: '';
        $isText = str_starts_with($mime, 'text/') || in_array($mime, ['application/csv', 'application/x-empty'], true);
        if (!in_array($ext, ['csv', 'txt'], true) || !$isText || str_contains($head, "\0")) {
            return 'File harus berupa CSV (teks). Di Excel: Simpan Sebagai → CSV UTF-8.';
        }
        return null;
    }
}
