<?php
declare(strict_types=1);

use App\Http\Middleware\ClientIpMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Http\Middleware\SessionMiddleware;
use Psr\Container\ContainerInterface;
use Slim\App;

/**
 * Middleware global. Slim menjalankan middleware yang TERAKHIR ditambahkan paling dulu.
 * Urutan eksekusi: [SecurityHeaders → Error (di Kernel)] → Session → BodyParsing → Csrf → Routing.
 */
return static function (App $app, ContainerInterface $c): void {
    $app->addRoutingMiddleware();
    $app->add(CsrfMiddleware::class);
    $app->addBodyParsingMiddleware();
    $app->add(SessionMiddleware::class);
    $app->add(ClientIpMiddleware::class);
};
