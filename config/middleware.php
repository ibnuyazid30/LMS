<?php
declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Slim\App;

/**
 * Middleware global. Slim menjalankan middleware yang terakhir ditambahkan paling dulu,
 * jadi urutan eksekusi adalah kebalikan dari urutan di bawah.
 */
return static function (App $app, ContainerInterface $c): void {
    $app->addBodyParsingMiddleware();
    $app->addRoutingMiddleware();
};
