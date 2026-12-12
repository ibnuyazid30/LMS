<?php
declare(strict_types=1);

// Peta tipe job => handler (lihat App\Worker\Worker).
return [
    'import_users' => App\Jobs\ImportUsersJob::class,
    'convert_document' => App\Jobs\ConvertDocumentJob::class,
    'import_questions' => App\Jobs\ImportQuestionsJob::class,
    'grade_attempt' => App\Jobs\GradeAttemptJob::class,
];
