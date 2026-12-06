<?php
declare(strict_types=1);

namespace App;

use App\Http\ErrorHandler;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Infra\Config;
use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Factory\AppFactory;

final class Kernel
{
    /**
     * Membangun aplikasi Slim lengkap dengan container, middleware dan route.
     *
     * @param array<string,mixed> $overrides definisi container pengganti (untuk tes)
     */
    public static function create(Config $config, array $overrides = []): App
    {
        date_default_timezone_set((string) $config->get('APP_TIMEZONE', 'Asia/Jakarta'));
        $container = self::container($config, $overrides);

        AppFactory::setContainer($container);
        $app = AppFactory::create();

        (require $config->path('config/routes.php'))($app);
        (require $config->path('config/middleware.php'))($app, $container);

        $debug = $config->bool('APP_DEBUG', false);
        $errors = $app->addErrorMiddleware($debug, !$config->isTesting(), false);
        $errors->setDefaultErrorHandler($container->get(ErrorHandler::class));
        // Paling luar: header keamanan juga berlaku untuk halaman error.
        $app->add(SecurityHeadersMiddleware::class);

        return $app;
    }

    /** @param array<string,mixed> $overrides */
    public static function container(Config $config, array $overrides = []): ContainerInterface
    {
        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);
        if (!$config->bool('APP_DEBUG', false) && !$config->isTesting() && $overrides === []) {
            $builder->enableCompilation($config->path('storage/cache/di'));
        }
        $builder->addDefinitions((require $config->path('config/container.php'))($config));
        if ($overrides) {
            $builder->addDefinitions($overrides);
        }
        return $builder->build();
    }
}
