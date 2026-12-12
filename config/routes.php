<?php
declare(strict_types=1);

use App\Http\Controllers\Admin\CohortController;
use App\Http\Controllers\Admin\CourseController as AdminCourseController;
use App\Http\Controllers\Admin\ImportController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AttemptController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\CourseItemController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\QuestionBankController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\QuestionImportController;
use App\Http\Controllers\QuizAdminController;
use App\Http\Controllers\QuizController;
use App\Http\Controllers\QuizResultController;
use App\Http\Controllers\GradebookController;
use App\Http\Controllers\GradeSettingsController;
use App\Http\Controllers\ManualGradeController;
use App\Http\Controllers\QuizSlotController;
use App\Http\Controllers\SectionController;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\RoleMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy as Group;

return static function (App $app): void {
    $app->get('/health', HealthController::class);
    $app->get('/login', [AuthController::class, 'showLogin']);
    $app->post('/login', [AuthController::class, 'login']);
    // Konten HTML ber-sandbox: tanpa session, hak akses lewat token bertanda tangan.
    $app->get('/konten/{exp:[0-9]+}/{sig:[A-Za-z0-9_-]{32}}/{dir:[0-9a-f]{32}}/{path:.+}', ContentController::class);

    // Semua route di bawah wajib login.
    $app->group('', function (Group $g) {
        $g->post('/logout', [AuthController::class, 'logout']);
        $g->get('/akun/password', [AuthController::class, 'showChangePassword']);
        $g->post('/akun/password', [AuthController::class, 'changePassword']);
        $g->get('/', DashboardController::class);

        // Kelas (otorisasi per kelas dicek di controller lewat CourseGuard)
        $g->group('/kelas/{id:[0-9]+}', function (Group $k) {
            $k->get('', [CourseController::class, 'show']);
            $k->get('/anggota', [CourseController::class, 'members']);
            $k->post('/anggota', [CourseController::class, 'enrol']);
            $k->post('/anggota/{uid:[0-9]+}/hapus', [CourseController::class, 'unenrol']);
            $k->post('/rombel', [CourseController::class, 'attachCohort']);
            $k->post('/rombel/{cid:[0-9]+}/hapus', [CourseController::class, 'detachCohort']);
            $k->post('/topik', [SectionController::class, 'store']);
            $k->post('/topik/urutan', [SectionController::class, 'reorder']);
            $k->post('/topik/{sid:[0-9]+}', [SectionController::class, 'update']);
            $k->post('/topik/{sid:[0-9]+}/hapus', [SectionController::class, 'delete']);
            $k->get('/topik/{sid:[0-9]+}/materi/baru', [MaterialController::class, 'create']);
            $k->post('/topik/{sid:[0-9]+}/materi/baru', [MaterialController::class, 'store']);
            $k->get('/materi/{mid:[0-9]+}', [MaterialController::class, 'show']);
            $k->get('/materi/{mid:[0-9]+}/ubah', [MaterialController::class, 'edit']);
            $k->post('/materi/{mid:[0-9]+}/ubah', [MaterialController::class, 'update']);
            $k->post('/materi/{mid:[0-9]+}/hapus', [MaterialController::class, 'delete']);
            $k->get('/materi/{mid:[0-9]+}/unduh', [MaterialController::class, 'download']);
            $k->get('/materi/{mid:[0-9]+}/pdf', [MaterialController::class, 'pdf']);
            $k->post('/materi/{mid:[0-9]+}/scorm', [MaterialController::class, 'scormCommit']);
            $k->get('/materi/{mid:[0-9]+}/laporan', [MaterialController::class, 'report']);
            $k->post('/item/urutan', [CourseItemController::class, 'reorder']);

            // Kuis
            $k->get('/kuis/{qid:[0-9]+}', [QuizController::class, 'show']);
            $k->post('/kuis/{qid:[0-9]+}/mulai', [QuizController::class, 'start']);
            $k->get('/topik/{sid:[0-9]+}/kuis/baru', [QuizAdminController::class, 'create']);
            $k->post('/topik/{sid:[0-9]+}/kuis/baru', [QuizAdminController::class, 'store']);
            $k->get('/kuis/{qid:[0-9]+}/ubah', [QuizAdminController::class, 'edit']);
            $k->post('/kuis/{qid:[0-9]+}/ubah', [QuizAdminController::class, 'update']);
            $k->post('/kuis/{qid:[0-9]+}/hapus', [QuizAdminController::class, 'delete']);
            $k->get('/kuis/{qid:[0-9]+}/soal', [QuizSlotController::class, 'index']);
            $k->post('/kuis/{qid:[0-9]+}/soal/tambah', [QuizSlotController::class, 'add']);
            $k->post('/kuis/{qid:[0-9]+}/soal/acak', [QuizSlotController::class, 'random']);
            $k->post('/kuis/{qid:[0-9]+}/soal/urutan', [QuizSlotController::class, 'reorder']);
            $k->post('/kuis/{qid:[0-9]+}/soal/{slid:[0-9]+}/nilai', [QuizSlotController::class, 'maxmark']);
            $k->post('/kuis/{qid:[0-9]+}/soal/{slid:[0-9]+}/hapus', [QuizSlotController::class, 'remove']);
            $k->get('/kuis/{qid:[0-9]+}/hasil', [QuizResultController::class, 'results']);
            $k->post('/kuis/{qid:[0-9]+}/attempt/{aid:[0-9]+}/hapus', [QuizResultController::class, 'deleteAttempt']);
            $k->get('/kuis/{qid:[0-9]+}/penilaian', [QuizResultController::class, 'grading']);
            $k->get('/kuis/{qid:[0-9]+}/penilaian/{slot:[0-9]+}', [QuizResultController::class, 'gradeSlot']);
            $k->post('/kuis/{qid:[0-9]+}/penilaian/{slot:[0-9]+}', [QuizResultController::class, 'saveSlot']);
            $k->get('/kuis/{qid:[0-9]+}/statistik', [GradebookController::class, 'statistics']);
            $k->get('/nilai', [GradebookController::class, 'index']);
            $k->get('/nilai/ekspor', [GradebookController::class, 'export']);
            $k->get('/nilai/pengaturan', [GradeSettingsController::class, 'edit']);
            $k->post('/nilai/pengaturan', [GradeSettingsController::class, 'update']);
            $k->get('/nilai/kolom/baru', [ManualGradeController::class, 'create']);
            $k->post('/nilai/kolom/baru', [ManualGradeController::class, 'store']);
            $k->get('/nilai/kolom/{kid:[0-9]+}', [ManualGradeController::class, 'show']);
            $k->post('/nilai/kolom/{kid:[0-9]+}', [ManualGradeController::class, 'save']);
            $k->get('/nilai/kolom/{kid:[0-9]+}/ubah', [ManualGradeController::class, 'edit']);
            $k->post('/nilai/kolom/{kid:[0-9]+}/ubah', [ManualGradeController::class, 'update']);
            $k->post('/nilai/kolom/{kid:[0-9]+}/hapus', [ManualGradeController::class, 'delete']);
            $k->post('/nilai/kolom/{kid:[0-9]+}/impor', [ManualGradeController::class, 'import']);
            $k->get('/nilai/kolom/{kid:[0-9]+}/templat', [ManualGradeController::class, 'template']);

            // Bank soal (guru/admin kelas)
            $k->get('/bank-soal', [QuestionBankController::class, 'index']);
            $k->post('/bank-soal/kategori', [QuestionBankController::class, 'categoryStore']);
            $k->post('/bank-soal/kategori/{cid:[0-9]+}', [QuestionBankController::class, 'categoryUpdate']);
            $k->post('/bank-soal/kategori/{cid:[0-9]+}/hapus', [QuestionBankController::class, 'categoryDelete']);
            $k->get('/bank-soal/soal/baru', [QuestionController::class, 'create']);
            $k->post('/bank-soal/soal/baru', [QuestionController::class, 'store']);
            $k->post('/bank-soal/soal/pindah', [QuestionBankController::class, 'moveMany']);
            $k->post('/bank-soal/soal/hapus', [QuestionBankController::class, 'deleteMany']);
            $k->get('/bank-soal/soal/{qid:[0-9]+}', [QuestionController::class, 'show']);
            $k->get('/bank-soal/soal/{qid:[0-9]+}/ubah', [QuestionController::class, 'edit']);
            $k->post('/bank-soal/soal/{qid:[0-9]+}/ubah', [QuestionController::class, 'update']);
            $k->post('/bank-soal/soal/{qid:[0-9]+}/hapus', [QuestionController::class, 'delete']);
            $k->get('/bank-soal/file/{vid:[0-9]+}/{area}/{file:.+}', [QuestionBankController::class, 'file']);
            $k->get('/bank-soal/impor', [QuestionImportController::class, 'form']);
            $k->post('/bank-soal/impor', [QuestionImportController::class, 'upload']);
            $k->get('/bank-soal/impor/{jid:[0-9]+}', [QuestionImportController::class, 'show']);
            $k->get('/bank-soal/ekspor', [QuestionBankController::class, 'export']);
        });

        // Pengerjaan attempt (kepemilikan dicek di controller)
        $g->group('/attempt/{aid:[0-9]+}', function (Group $t) {
            $t->get('', [AttemptController::class, 'page']);
            $t->post('/halaman', [AttemptController::class, 'savePage']);
            $t->post('/simpan', [AttemptController::class, 'saveJson']);
            $t->get('/ringkasan', [AttemptController::class, 'summary']);
            $t->post('/kirim', [AttemptController::class, 'submit']);
            $t->get('/tinjau', [AttemptController::class, 'review']);
            $t->get('/file/{vid:[0-9]+}/{area}/{file:.+}', [AttemptController::class, 'file']);
            $t->post('/nilai/{slot:[0-9]+}', [QuizResultController::class, 'override']);
        });

        // Area admin
        $g->group('/admin', function (Group $a) {
            $a->get('/pengguna', [UserController::class, 'index']);
            $a->get('/pengguna/baru', [UserController::class, 'create']);
            $a->post('/pengguna/baru', [UserController::class, 'store']);
            $a->get('/pengguna/{id:[0-9]+}', [UserController::class, 'edit']);
            $a->post('/pengguna/{id:[0-9]+}', [UserController::class, 'update']);
            $a->post('/pengguna/{id:[0-9]+}/reset-password', [UserController::class, 'resetPassword']);

            $a->get('/kelas', [AdminCourseController::class, 'index']);
            $a->get('/kelas/baru', [AdminCourseController::class, 'create']);
            $a->post('/kelas/baru', [AdminCourseController::class, 'store']);
            $a->get('/kelas/{id:[0-9]+}', [AdminCourseController::class, 'edit']);
            $a->post('/kelas/{id:[0-9]+}', [AdminCourseController::class, 'update']);
            $a->post('/kelas/{id:[0-9]+}/hapus', [AdminCourseController::class, 'delete']);

            $a->get('/rombel', [CohortController::class, 'index']);
            $a->get('/rombel/baru', [CohortController::class, 'create']);
            $a->post('/rombel/baru', [CohortController::class, 'store']);
            $a->get('/rombel/{id:[0-9]+}', [CohortController::class, 'edit']);
            $a->post('/rombel/{id:[0-9]+}', [CohortController::class, 'update']);
            $a->post('/rombel/{id:[0-9]+}/hapus', [CohortController::class, 'delete']);
            $a->post('/rombel/{id:[0-9]+}/anggota', [CohortController::class, 'addMembers']);
            $a->post('/rombel/{id:[0-9]+}/anggota/{uid:[0-9]+}/hapus', [CohortController::class, 'removeMember']);

            $a->get('/impor', [ImportController::class, 'index']);
            $a->post('/impor/pengguna', [ImportController::class, 'uploadUsers']);
            $a->get('/impor/contoh-pengguna.csv', [ImportController::class, 'sample']);
            $a->get('/impor/{id:[0-9]+}', [ImportController::class, 'show']);
            $a->get('/impor/{id:[0-9]+}/gagal.csv', [ImportController::class, 'failedCsv']);
        })->add(new RoleMiddleware('admin'));
    })->add(AuthMiddleware::class);
};
