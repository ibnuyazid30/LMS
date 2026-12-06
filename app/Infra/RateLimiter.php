<?php
declare(strict_types=1);

namespace App\Infra;

/**
 * Rate limiter fixed-window di Redis. Kunci disimpan sebagai "rl:{key}" dengan TTL = jendela waktu.
 */
final class RateLimiter
{
    private const HIT = <<<'LUA'
local n = redis.call('INCR', KEYS[1])
if n == 1 then redis.call('EXPIRE', KEYS[1], ARGV[1]) end
return n
LUA;

    public function __construct(private \Redis $redis)
    {
    }

    /** Catat satu hit; kembalikan jumlah hit di jendela ini. */
    public function hit(string $key, int $windowSec): int
    {
        return (int) $this->redis->eval(self::HIT, ['rl:' . $key, $windowSec], 1);
    }

    /** Catat hit lalu kembalikan true jika masih dalam batas. */
    public function attempt(string $key, int $max, int $windowSec): bool
    {
        return $this->hit($key, $windowSec) <= $max;
    }

    /** True jika jumlah hit sudah mencapai batas (tanpa menambah hit). */
    public function tooMany(string $key, int $max): bool
    {
        return (int) $this->redis->get('rl:' . $key) >= $max;
    }

    public function clear(string $key): void
    {
        $this->redis->del('rl:' . $key);
    }

    /** Detik sampai jendela berakhir. */
    public function availableIn(string $key): int
    {
        return max(0, (int) $this->redis->ttl('rl:' . $key));
    }
}
