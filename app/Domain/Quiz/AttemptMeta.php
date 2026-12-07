<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Infra\Db;

/**
 * Ringkasan attempt di Redis agar autosave (jalur terpanas) tidak perlu membaca DB.
 * Hash `attempt:{id}` (TTL 12 jam) + ZSET `attempts:deadlines` (skor = batas waktu epoch).
 */
final class AttemptMeta
{
    public const DEADLINES = 'attempts:deadlines';
    private const TTL = 43200;

    public function __construct(private \Redis $redis, private Db $db)
    {
    }

    /** @param array<string,mixed> $attempt baris quiz_attempts (layout ter-decode) @param array<string,mixed> $quiz */
    public function put(array $attempt, array $quiz): array
    {
        $deadline = $attempt['deadline_at'] ? strtotime((string) $attempt['deadline_at']) : 0;
        $slots = [];
        foreach ($attempt['layout'] as $s) {
            $slots[(int) $s['slot']] = array_intersect_key($s, array_flip(['qtype', 'single', 'order', 'stems', 'choices', 'subs']));
        }
        $meta = [
            'user_id' => (int) $attempt['user_id'],
            'quiz_id' => (int) $attempt['quiz_id'],
            'status' => (string) $attempt['status'],
            'deadline' => (int) $deadline,
            'tab_policy' => (string) $quiz['tab_policy'],
            'tab_limit' => (int) $quiz['tab_limit'],
            'slots' => $slots,
        ];
        $key = $this->key((int) $attempt['id']);
        $this->redis->hMSet($key, ['slots' => json_encode($slots, JSON_THROW_ON_ERROR)] + array_diff_key($meta, ['slots' => 1]));
        $this->redis->expire($key, self::TTL);
        if ($deadline > 0 && $attempt['status'] === 'in_progress') {
            $this->redis->zAdd(self::DEADLINES, $deadline, (string) $attempt['id']);
        }
        return $meta;
    }

    public function get(int $attemptId): ?array
    {
        $h = $this->redis->hGetAll($this->key($attemptId));
        if (is_array($h) && isset($h['user_id'], $h['slots'])) {
            return [
                'user_id' => (int) $h['user_id'],
                'quiz_id' => (int) $h['quiz_id'],
                'status' => (string) $h['status'],
                'deadline' => (int) $h['deadline'],
                'tab_policy' => (string) $h['tab_policy'],
                'tab_limit' => (int) $h['tab_limit'],
                'slots' => json_decode((string) $h['slots'], true) ?: [],
            ];
        }
        $a = $this->db->one('SELECT * FROM quiz_attempts WHERE id = ?', [$attemptId]);
        if ($a === null) {
            return null;
        }
        $a['layout'] = json_decode((string) $a['layout'], true) ?: [];
        $quiz = $this->db->one('SELECT tab_policy, tab_limit FROM quizzes WHERE id = ?', [$a['quiz_id']]);
        return $this->put($a, $quiz);
    }

    public function setStatus(int $attemptId, string $status): void
    {
        if ($this->redis->exists($this->key($attemptId))) {
            $this->redis->hSet($this->key($attemptId), 'status', $status);
        }
        if ($status !== 'in_progress') {
            $this->redis->zRem(self::DEADLINES, (string) $attemptId);
        }
    }

    public function forget(int $attemptId): void
    {
        $this->redis->del($this->key($attemptId));
        $this->redis->zRem(self::DEADLINES, (string) $attemptId);
    }

    /** @return list<int> attempt dengan batas waktu ≤ $until */
    public function due(int $until): array
    {
        return array_map('intval', $this->redis->zRangeByScore(self::DEADLINES, '-inf', (string) $until, ['limit' => [0, 500]]) ?: []);
    }

    private function key(int $id): string
    {
        return 'attempt:' . $id;
    }
}
