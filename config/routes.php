<?php
declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AuthMiddleware;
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
    })->add(AuthMiddleware::class);
};
