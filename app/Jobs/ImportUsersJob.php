<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Job\JobRepository;
use App\Domain\User\UserCsvImporter;
use App\Infra\Audit;
use App\Worker\JobHandler;

/** payload: {job_id:int, path:string} */
final class ImportUsersJob implements JobHandler
{
    public function __construct(
        private UserCsvImporter $importer,
        private JobRepository $jobs,
        private Audit $audit,
    ) {
    }

    public function handle(array $payload): void
    {
        $jobId = (int) $payload['job_id'];
        $path = (string) $payload['path'];
        if (!is_file($path)) {
            throw new \RuntimeException('File impor tidak ditemukan.');
        }
        $this->jobs->start($jobId);
        try {
            $report = $this->importer->import($path, fn (int $done) => $this->jobs->progress($jobId, $done));
        } catch (\DomainException $e) {
            // Kesalahan isi file (mis. kolom wajib hilang): tidak perlu dicoba ulang.
            $this->jobs->fail($jobId, $e->getMessage());
            @unlink($path);
            return;
        }
        $this->jobs->finish($jobId, $report);
        $job = $this->jobs->find($jobId);
        $this->audit->log($job['created_by'] ?? null, 'import.users', 'job', $jobId, [
            'total' => $report['total'], 'created' => $report['created'],
            'updated' => $report['updated'], 'failed' => count($report['failed']),
        ]);
        @unlink($path);
    }

    public function failed(array $payload, \Throwable $error): void
    {
        $this->jobs->fail((int) $payload['job_id'], $error->getMessage());
    }
}
