<?php
declare(strict_types=1);

use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\RoleMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy as Group;

return static function (App $app): void {
    $app->get('/health', HealthController::class);
    $app->get('/login', [AuthController::class, 'showLogin']);
    $app->post('/login', [AuthController::class, 'login']);

    // Semua route di bawah wajib login.
    $app->group('', function (Group $g) {
        $g->post('/logout', [AuthController::class, 'logout']);
        $g->get('/akun/password', [AuthController::class, 'showChangePassword']);
        $g->post('/akun/password', [AuthController::class, 'changePassword']);
        $g->get('/', DashboardController::class);

        // Area admin
        $g->group('/admin', function (Group $a) {
            $a->get('/pengguna', [UserController::class, 'index']);
            $a->get('/pengguna/baru', [UserController::class, 'create']);
            $a->post('/pengguna/baru', [UserController::class, 'store']);
            $a->get('/pengguna/{id:[0-9]+}', [UserController::class, 'edit']);
            $a->post('/pengguna/{id:[0-9]+}', [UserController::class, 'update']);
            $a->post('/pengguna/{id:[0-9]+}/reset-password', [UserController::class, 'resetPassword']);
        })->add(new RoleMiddleware('admin'));
    })->add(AuthMiddleware::class);
};
