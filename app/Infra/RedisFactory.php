<?php
declare(strict_types=1);

namespace App\Infra;

final class RedisFactory
{
    public static function create(Config $config, ?int $db = null): \Redis
    {
        $redis = new \Redis();
        $host = (string) $config->get('REDIS_HOST', '127.0.0.1');
        $port = $config->int('REDIS_PORT', 6379);
        // Koneksi persisten di PHP-FPM menghindari handshake TCP per request.
        if ($config->bool('REDIS_PERSISTENT', PHP_SAPI !== 'cli')) {
            $redis->pconnect($host, $port, 1.5, 'lms');
        } else {
            $redis->connect($host, $port, 1.5);
        }
        $password = (string) $config->get('REDIS_PASSWORD', '');
        if ($password !== '') {
            $redis->auth($password);
        }
        $redis->select($db ?? $config->int('REDIS_DB', 0));
        $redis->setOption(\Redis::OPT_READ_TIMEOUT, 3);
        return $redis;
    }
}
