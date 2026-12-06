<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Job\JobRepository;
use App\Domain\Question\Moodle\QuestionImporter;
use App\Infra\Audit;
use App\Infra\Db;
use App\Worker\JobHandler;

/** payload: {job_id:int, path:string, course_id:int, category_id:int} */
final class ImportQuestionsJob implements JobHandler
{
    public function __construct(
        private QuestionImporter $importer,
        private JobRepository $jobs,
        private Audit $audit,
        private Db $db,
    ) {
    }

    public function handle(array $payload): void
    {
        $jobId = (int) $payload['job_id'];
        $path = (string) $payload['path'];
        if (!is_file($path)) {
            throw new \RuntimeException('File impor tidak ditemukan.');
        }
        $job = $this->jobs->find($jobId);
        $userId = isset($job['created_by']) ? (int) $job['created_by'] : 0;
        $courseId = (int) $payload['course_id'];
        $countQuestions = fn () => (int) $this->db->value(
            'SELECT count(*) FROM questions q JOIN question_categories c ON c.id = q.category_id WHERE c.course_id = ?', [$courseId]);
        $before = $countQuestions();
        $this->jobs->start($jobId);
        try {
            $report = $this->importer->import($path, (int) $payload['course_id'], (int) $payload['category_id'], $userId,
                fn (int $done) => $this->jobs->progress($jobId, $done));
        } catch (\DomainException $e) {
            // Isi file salah (XML rusak, DOCTYPE, bukan Moodle XML): tidak perlu dicoba ulang.
            $this->jobs->fail($jobId, $e->getMessage());
            @unlink($path);
            return;
        } catch (\Throwable $e) {
            // Sebagian soal mungkin sudah tersimpan: JANGAN dicoba ulang (soal akan tergandakan).
            $saved = $countQuestions() - $before;
            $this->jobs->fail($jobId, sprintf('Impor terhenti: %s. %d soal sudah tersimpan; periksa bank soal sebelum mengimpor ulang.',
                rtrim($e->getMessage(), '.'), $saved));
            error_log("import_questions #$jobId terhenti: " . $e->getMessage());
            @unlink($path);
            return;
        }
        $this->jobs->finish($jobId, $report);
        $this->audit->log($userId ?: null, 'import.questions', 'job', $jobId, [
            'course_id' => (int) $payload['course_id'], 'category_id' => (int) $payload['category_id'],
            'total' => $report['total'], 'imported' => $report['imported'], 'skipped' => $report['skipped'],
        ]);
        @unlink($path);
    }

    public function failed(array $payload, \Throwable $error): void
    {
        $this->jobs->fail((int) $payload['job_id'], $error->getMessage());
        @unlink((string) ($payload['path'] ?? ''));
    }
}
