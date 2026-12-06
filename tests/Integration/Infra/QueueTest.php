<?php
declare(strict_types=1);

namespace Tests\Integration\Infra;

use App\Infra\Queue;
use PHPUnit\Framework\TestCase;

final class QueueTest extends TestCase
{
    private \Redis $redis;
    private Queue $queue;

    protected function setUp(): void
    {
        $this->redis = new \Redis();
        $this->redis->connect('127.0.0.1', 6379);
        $this->redis->select(15);
        $this->redis->flushDB();
        $this->queue = new Queue($this->redis);
    }

    public function test_push_reserve_ack(): void
    {
        $id = $this->queue->push('demo', ['a' => 1]);
        $job = $this->queue->reserve(1);
        self::assertSame($id, $job['id']);
        self::assertSame('demo', $job['type']);
        self::assertSame(['a' => 1], $job['payload']);
        self::assertSame(1, $job['attempts']);
        $this->queue->ack($job);
        self::assertNull($this->queue->reserve(1));
        self::assertSame(0, $this->queue->stats()['processing']);
    }

    public function test_fifo_order(): void
    {
        $a = $this->queue->push('t', ['n' => 1]);
        $b = $this->queue->push('t', ['n' => 2]);
        self::assertSame($a, $this->queue->reserve(1)['id']);
        self::assertSame($b, $this->queue->reserve(1)['id']);
    }

    public function test_unacked_job_is_recovered(): void
    {
        $id = $this->queue->push('t', []);
        $this->queue->reserve(1);
        self::assertNull($this->queue->reserve(1));
        self::assertSame(1, $this->queue->recoverStale(0));
        $again = $this->queue->reserve(1);
        self::assertSame($id, $again['id']);
        self::assertSame(2, $again['attempts']);
    }

    public function test_fresh_reservation_is_not_recovered(): void
    {
        $this->queue->push('t', []);
        $this->queue->reserve(1);
        self::assertSame(0, $this->queue->recoverStale(300));
    }

    public function test_delayed_job_not_available_until_due(): void
    {
        $this->queue->push('t', [], 60);
        self::assertNull($this->queue->reserve(1));
        self::assertSame(1, $this->queue->stats()['delayed']);
    }

    public function test_release_and_bury(): void
    {
        $this->queue->push('t', []);
        $job = $this->queue->reserve(1);
        $this->queue->release($job, 0);
        $job = $this->queue->reserve(1);
        self::assertNotNull($job);
        $this->queue->bury($job, 'rusak');
        self::assertSame(['ready' => 0, 'processing' => 0, 'delayed' => 0, 'dead' => 1], $this->queue->stats());
    }
}
