<?php
declare(strict_types=1);

use App\Infra\Config;
use App\Kernel;

// Server pengembangan `php -S ... public/index.php`: file statis dilayani langsung.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

require dirname(__DIR__) . '/vendor/autoload.php';

Kernel::create(Config::load(dirname(__DIR__)))->run();
