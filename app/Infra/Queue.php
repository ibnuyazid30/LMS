<?php
declare(strict_types=1);

namespace App\Infra;

/**
 * Antrean job andal di Redis.
 *
 *  {p}ready      list  id job yang siap diproses (FIFO)
 *  {p}processing list  id job yang sedang dipegang worker (dipindah atomik dengan BLMOVE)
 *  {p}delayed    zset  id job tertunda, skor = waktu jatuh tempo
 *  {p}dead       list  id job yang gagal permanen
 *  {p}job:{id}   hash  type, payload (JSON), attempts, reserved_at, error
 *
 * Jika worker mati di tengah job, recoverStale() mengembalikan job ke ready.
 */
final class Queue
{
    private const PROMOTE = <<<'LUA'
local ids = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1], 'LIMIT', 0, 100)
for _, id in ipairs(ids) do
  if redis.call('ZREM', KEYS[1], id) == 1 then redis.call('RPUSH', KEYS[2], id) end
end
return #ids
LUA;

    public function __construct(private \Redis $redis, private string $prefix = 'q:')
    {
    }

    /** @param array<string,mixed> $payload */
    public function push(string $type, array $payload, int $delaySec = 0): string
    {
        $id = bin2hex(random_bytes(10));
        $this->redis->hMSet($this->prefix . 'job:' . $id, [
            'type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'created_at' => time(),
        ]);
        if ($delaySec > 0) {
            $this->redis->zAdd($this->prefix . 'delayed', time() + $delaySec, $id);
        } else {
            $this->redis->rPush($this->prefix . 'ready', $id);
        }
        return $id;
    }

    /** @return array{id:string,type:string,payload:array<string,mixed>,attempts:int}|null */
    public function reserve(int $timeoutSec): ?array
    {
        $this->promoteDue();
        // rawCommand agar tidak bergantung pada versi phpredis (BLMOVE butuh Redis >= 6.2).
        $id = $this->redis->rawCommand('BLMOVE', $this->prefix . 'ready', $this->prefix . 'processing', 'LEFT', 'RIGHT', (string) $timeoutSec);
        if (!is_string($id) || $id === '') {
            return null;
        }
        $key = $this->prefix . 'job:' . $id;
        $attempts = (int) $this->redis->hIncrBy($key, 'attempts', 1);
        $this->redis->hSet($key, 'reserved_at', (string) time());
        $data = $this->redis->hMGet($key, ['type', 'payload']);
        if (!is_array($data) || !is_string($data['type'] ?? null)) {
            // Data job hilang (mis. dihapus manual): buang dari processing.
            $this->redis->lRem($this->prefix . 'processing', $id, 1);
            return null;
        }
        return [
            'id' => $id,
            'type' => $data['type'],
            'payload' => json_decode((string) $data['payload'], true) ?: [],
            'attempts' => $attempts,
        ];
    }

    public function ack(array $job): void
    {
        $this->redis->multi()
            ->lRem($this->prefix . 'processing', $job['id'], 1)
            ->del($this->prefix . 'job:' . $job['id'])
            ->exec();
    }

    public function release(array $job, int $delaySec): void
    {
        $this->redis->lRem($this->prefix . 'processing', $job['id'], 1);
        if ($delaySec > 0) {
            $this->redis->zAdd($this->prefix . 'delayed', time() + $delaySec, $job['id']);
        } else {
            $this->redis->rPush($this->prefix . 'ready', $job['id']);
        }
    }

    public function bury(array $job, string $error): void
    {
        $this->redis->multi()
            ->lRem($this->prefix . 'processing', $job['id'], 1)
            ->hSet($this->prefix . 'job:' . $job['id'], 'error', mb_substr($error, 0, 2000))
            ->lPush($this->prefix . 'dead', $job['id'])
            ->exec();
    }

    /** Kembalikan job yang dipegang lebih lama dari $olderThanSec ke antrean ready. */
    public function recoverStale(int $olderThanSec): int
    {
        $recovered = 0;
        $limit = time() - $olderThanSec;
        foreach ($this->redis->lRange($this->prefix . 'processing', 0, -1) ?: [] as $id) {
            $reservedAt = (int) $this->redis->hGet($this->prefix . 'job:' . $id, 'reserved_at');
            if ($reservedAt <= $limit && $this->redis->lRem($this->prefix . 'processing', $id, 1) > 0) {
                $this->redis->rPush($this->prefix . 'ready', $id);
                $recovered++;
            }
        }
        return $recovered;
    }

    public function promoteDue(): int
    {
        return (int) $this->redis->eval(self::PROMOTE, [$this->prefix . 'delayed', $this->prefix . 'ready', time()], 2);
    }

    /** @return array{ready:int,processing:int,delayed:int,dead:int} */
    public function stats(): array
    {
        return [
            'ready' => (int) $this->redis->lLen($this->prefix . 'ready'),
            'processing' => (int) $this->redis->lLen($this->prefix . 'processing'),
            'delayed' => (int) $this->redis->zCard($this->prefix . 'delayed'),
            'dead' => (int) $this->redis->lLen($this->prefix . 'dead'),
        ];
    }
}
