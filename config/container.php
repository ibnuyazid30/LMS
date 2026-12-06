<?php
declare(strict_types=1);

use App\Http\ErrorHandler;
use App\Http\Session\NativeSession;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Config;
use App\Infra\Db;
use App\Infra\RedisFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Slim\Psr7\Factory\ResponseFactory;

use function DI\factory;

return static fn (Config $config): array => [
    Config::class => $config,
    Db::class => factory(static fn () => Db::connect($config, testing: $config->isTesting())),
    \Redis::class => factory(static fn () => RedisFactory::create($config)),
    SessionStore::class => factory(static fn () => new NativeSession($config)),
    View::class => factory(static fn () => new View($config)),
    ResponseFactoryInterface::class => factory(static fn () => new ResponseFactory()),
    ErrorHandler::class => factory(static fn (ContainerInterface $c) => new ErrorHandler(
        $c->get(ResponseFactoryInterface::class),
        $c->get(View::class),
        $config->bool('APP_DEBUG', false),
    )),
];
