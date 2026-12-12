<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Http\ErrorHandler;
use App\Http\View;
use App\Infra\Config;
use App\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Produksi (APP_DEBUG=false) memakai container PHP-DI yang dikompilasi. Semua definisi di
 * config/container.php harus bisa dikompilasi; kalau tidak, aplikasi mati total di produksi.
 */
final class KernelCompiledTest extends TestCase
{
    public function test_container_compiles_in_production_mode(): void
    {
        $dir = sys_get_temp_dir() . '/lms-di-' . bin2hex(random_bytes(4));
        $config = Config::fromArray([
            'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'DI_CACHE_PATH' => $dir, 'APP_KEY' => str_repeat('k', 32),
        ], dirname(__DIR__, 2));
        try {
            $c = Kernel::container($config);
            self::assertFileExists($dir . '/CompiledContainer.php', 'container benar-benar dikompilasi');
            self::assertSame($config, $c->get(Config::class));
            self::assertInstanceOf(View::class, $c->get(View::class));
            self::assertInstanceOf(ErrorHandler::class, $c->get(ErrorHandler::class));
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }
}
