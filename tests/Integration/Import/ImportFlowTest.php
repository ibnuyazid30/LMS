<?php
declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Infra\Queue;
use App\Worker\Worker;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Support\HttpTestCase;

final class ImportFlowTest extends HttpTestCase
{
    private function upload(string $content, string $name = 'pengguna.csv'): UploadedFile
    {
        $f = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($f, $content);
        return new UploadedFile($f, $name, 'text/csv', strlen($content), UPLOAD_ERR_OK);
    }

    public function test_admin_uploads_csv_and_worker_processes_it(): void
    {
        $admin = $this->createUser('admin');
        $this->actingAs($admin);
        $r = $this->request('POST', '/admin/impor/pengguna', [], [], ['file' => $this->upload("nama,username,password,peran\nAni,ani.imp,awal1234,siswa\nX,,awal1234,siswa\n")]);
        self::assertSame(302, $r->getStatusCode());
        $jobId = (int) $this->db->value("SELECT id FROM jobs WHERE type = 'import_users' ORDER BY id DESC LIMIT 1");
        self::assertSame("/admin/impor/$jobId", $r->getHeaderLine('Location'));
        self::assertSame('queued', $this->db->value('SELECT status FROM jobs WHERE id = ?', [$jobId]));

        $worker = $this->app->getContainer()->get(Worker::class);
        self::assertTrue($worker->runOnce(1));

        $job = $this->db->one('SELECT status, report, progress FROM jobs WHERE id = ?', [$jobId]);
        self::assertSame('done', $job['status']);
        $report = json_decode($job['report'], true);
        self::assertSame(1, $report['created']);
        self::assertCount(1, $report['failed']);
        self::assertNotNull($this->db->one("SELECT id FROM users WHERE username = 'ani.imp'"));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_logs WHERE action = 'import.users' AND entity_id = ?", [$jobId]));

        $status = $this->body($this->get("/admin/impor/$jobId"));
        self::assertStringContainsString('Selesai', $status);
        $csv = $this->get("/admin/impor/$jobId/gagal.csv");
        self::assertSame('text/csv; charset=utf-8', $csv->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Username wajib diisi', $this->body($csv));
    }

    public function test_rejects_non_csv_file(): void
    {
        $this->actingAs($this->createUser('admin'));
        $png = "\x89PNG\r\n\x1a\n" . str_repeat("\0", 64);
        $r = $this->request('POST', '/admin/impor/pengguna', [], [], ['file' => $this->upload($png, 'data.csv')]);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('File harus berupa CSV', $this->body($r));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM jobs'));
    }

    public function test_teacher_cannot_import(): void
    {
        $this->actingAs($this->createUser('teacher'));
        self::assertSame(403, $this->request('POST', '/admin/impor/pengguna', [], [], ['file' => $this->upload("a\n")])->getStatusCode());
    }

    public function test_failed_job_is_marked_failed_after_retries(): void
    {
        $admin = $this->createUser('admin');
        $jobId = $this->db->insert('jobs', ['type' => 'import_users', 'created_by' => $admin['id'], 'payload' => ['path' => '/tidak/ada.csv']]);
        $queue = $this->app->getContainer()->get(Queue::class);
        $queue->push('import_users', ['job_id' => $jobId, 'path' => '/tidak/ada.csv']);
        $worker = $this->app->getContainer()->get(Worker::class);
        $worker->retryDelays = [0, 0];
        for ($i = 0; $i < 3; $i++) {
            $worker->runOnce(1);
        }
        self::assertSame('failed', $this->db->value('SELECT status FROM jobs WHERE id = ?', [$jobId]));
        self::assertSame(1, $queue->stats()['dead']);
    }

    public function test_sample_template_download(): void
    {
        $this->actingAs($this->createUser('admin'));
        $r = $this->get('/admin/impor/contoh-pengguna.csv');
        self::assertStringStartsWith('nama,username,email,password,peran,kelas,rombel', $this->body($r));
    }
}
