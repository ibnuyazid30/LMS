<?php
declare(strict_types=1);

namespace App\Ops;

use App\Infra\Config;

/** Mencegah perintah pengembangan (data contoh, load test) berjalan di server produksi tanpa sengaja. */
final class EnvGuard
{
    public static function refuseInProduction(Config $config, bool $force, string $what): void
    {
        if ($config->get('APP_ENV') === 'production' && !$force) {
            throw new \RuntimeException("$what ditolak karena APP_ENV=production: perintah ini membuat akun/data contoh "
                . 'atau menghapus data uji. Tambahkan --paksa bila memang disengaja.');
        }
    }
}
