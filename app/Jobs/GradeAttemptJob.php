<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Quiz\AttemptGrader;
use App\Worker\JobHandler;

/** payload: {attempt_id:int}. Idempoten: menilai ulang aman (nilai manual tidak ditimpa). */
final class GradeAttemptJob implements JobHandler
{
    public function __construct(private AttemptGrader $grader)
    {
    }

    public function handle(array $payload): void
    {
        $this->grader->grade((int) $payload['attempt_id']);
    }

    public function failed(array $payload, \Throwable $error): void
    {
        error_log('Penilaian attempt ' . ($payload['attempt_id'] ?? '?') . ' gagal: ' . $error->getMessage());
    }
}
