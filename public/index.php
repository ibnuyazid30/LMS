<?php
declare(strict_types=1);

use App\Infra\Config;
use App\Kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

Kernel::create(Config::load(dirname(__DIR__)))->run();
