<?php
declare(strict_types=1);

use App\Domain\Material\DocumentConverter;
use App\Domain\Material\LibreOfficeConverter;
use App\Domain\Question\HtmlSanitizer;
use App\Http\ErrorHandler;
use App\Http\Session\NativeSession;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Config;
use App\Infra\Db;
use App\Infra\Queue;
use App\Infra\RedisFactory;
use App\Infra\Storage\Storage;
use App\Infra\Storage\StorageFactory;
use App\Worker\Worker;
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
    Queue::class => factory(static fn (ContainerInterface $c) => new Queue($c->get(\Redis::class), (string) $config->get('QUEUE_PREFIX', 'q:'))),
    Worker::class => factory(static fn (ContainerInterface $c) => new Worker(
        $c->get(Queue::class),
        $c,
        require $config->path('config/jobs.php'),
    )),
    Storage::class => factory(static fn () => StorageFactory::create($config)),
    HtmlSanitizer::class => factory(static fn () => new HtmlSanitizer($config->path('storage/cache/purifier'))),
    DocumentConverter::class => factory(static fn () => new LibreOfficeConverter(
        (string) $config->get('SOFFICE_BINARY', 'soffice'),
        $config->int('OFFICE_TIMEOUT', 180),
    )),
    ResponseFactoryInterface::class => factory(static fn () => new ResponseFactory()),
    ErrorHandler::class => factory(static fn (ContainerInterface $c) => new ErrorHandler(
        $c->get(ResponseFactoryInterface::class),
        $c->get(View::class),
        $config->bool('APP_DEBUG', false),
    )),
];
