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

/**
 * Definisi layanan. Setiap factory menerima Config sebagai parameter (bukan menangkap variabel)
 * agar container bisa dikompilasi di produksi (PHP-DI menolak closure dengan `use`/tangkapan).
 * Config sendiri dipasang lewat Kernel::container() setelah container dibangun.
 */
return static fn (): array => [
    Db::class => factory(static fn (Config $config) => Db::connect($config, testing: $config->isTesting())),
    \Redis::class => factory(static fn (Config $config) => RedisFactory::create($config)),
    SessionStore::class => factory(static fn (Config $config) => new NativeSession($config)),
    View::class => factory(static fn (Config $config) => new View($config)),
    Queue::class => factory(static fn (ContainerInterface $c, Config $config) => new Queue($c->get(\Redis::class), (string) $config->get('QUEUE_PREFIX', 'q:'))),
    Worker::class => factory(static fn (ContainerInterface $c, Config $config) => new Worker(
        $c->get(Queue::class),
        $c,
        require $config->path('config/jobs.php'),
    )),
    Storage::class => factory(static fn (Config $config) => StorageFactory::create($config)),
    HtmlSanitizer::class => factory(static fn (Config $config) => new HtmlSanitizer($config->path('storage/cache/purifier'))),
    DocumentConverter::class => factory(static fn (Config $config) => new LibreOfficeConverter(
        (string) $config->get('SOFFICE_BINARY', 'soffice'),
        $config->int('OFFICE_TIMEOUT', 180),
    )),
    ResponseFactoryInterface::class => factory(static fn () => new ResponseFactory()),
    ErrorHandler::class => factory(static fn (ContainerInterface $c, Config $config) => new ErrorHandler(
        $c->get(ResponseFactoryInterface::class),
        $c->get(View::class),
        $config->bool('APP_DEBUG', false),
    )),
];
