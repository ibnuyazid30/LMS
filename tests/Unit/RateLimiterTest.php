<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Infra\RateLimiter;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    private \Redis $redis;
    private RateLimiter $limiter;

    protected function setUp(): void
    {
        $this->redis = new \Redis();
        $this->redis->connect('127.0.0.1', 6379);
        $this->redis->select(15);
        $this->redis->flushDB();
        $this->limiter = new RateLimiter($this->redis);
    }

    public function test_attempt_allows_up_to_max_then_blocks(): void
    {
        for ($i = 0; $i < 3; $i++) {
            self::assertTrue($this->limiter->attempt('k', 3, 60));
        }
        self::assertFalse($this->limiter->attempt('k', 3, 60));
        self::assertGreaterThan(0, $this->limiter->availableIn('k'));
        self::assertLessThanOrEqual(60, $this->limiter->availableIn('k'));
    }

    public function test_too_many_does_not_count_a_hit(): void
    {
        $this->limiter->hit('x', 60);
        self::assertFalse($this->limiter->tooMany('x', 2));
        self::assertFalse($this->limiter->tooMany('x', 2));
        $this->limiter->hit('x', 60);
        self::assertTrue($this->limiter->tooMany('x', 2));
    }

    public function test_clear_resets_counter(): void
    {
        $this->limiter->attempt('c', 1, 60);
        self::assertFalse($this->limiter->attempt('c', 1, 60));
        $this->limiter->clear('c');
        self::assertTrue($this->limiter->attempt('c', 1, 60));
    }

    public function test_window_has_expiry(): void
    {
        $this->limiter->hit('e', 30);
        $ttl = $this->redis->ttl('rl:e');
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(30, $ttl);
    }
}
