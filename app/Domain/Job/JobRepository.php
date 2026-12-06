<?php
declare(strict_types=1);

namespace App\Domain\Job;

use App\Infra\Db;

/** Status & laporan job yang terlihat oleh pengguna (impor, konversi, ...). */
final class JobRepository
{
    public function __construct(private Db $db)
    {
    }

    public function create(string $type, ?int $createdBy, array $payload): int
    {
        return $this->db->insert('jobs', ['type' => $type, 'created_by' => $createdBy, 'payload' => $payload]);
    }

    /** @return array<string,mixed>|null dengan report & payload sudah di-decode */
    public function find(int $id): ?array
    {
        $row = $this->db->one('SELECT * FROM jobs WHERE id = ?', [$id]);
        if ($row !== null) {
            $row['payload'] = json_decode((string) $row['payload'], true) ?: [];
            $row['report'] = $row['report'] !== null ? json_decode((string) $row['report'], true) : null;
        }
        return $row;
    }

    public function start(int $id): void
    {
        $this->db->exec("UPDATE jobs SET status = 'running', started_at = coalesce(started_at, now()), error = NULL WHERE id = ?", [$id]);
    }

    public function progress(int $id, int $done): void
    {
        $this->db->exec('UPDATE jobs SET progress = ? WHERE id = ?', [$done, $id]);
    }

    public function finish(int $id, array $report): void
    {
        $this->db->update('jobs', ['status' => 'done', 'report' => $report, 'finished_at' => new \DateTimeImmutable()], ['id' => $id]);
    }

    public function fail(int $id, string $error): void
    {
        $this->db->update('jobs', ['status' => 'failed', 'error' => mb_substr($error, 0, 2000), 'finished_at' => new \DateTimeImmutable()], ['id' => $id]);
    }

    /** @return list<array<string,mixed>> */
    public function recent(string $type, int $limit = 20): array
    {
        return $this->db->all(
            'SELECT j.id, j.status, j.progress, j.created_at, j.finished_at, j.payload->>\'original_name\' AS original_name, u.name AS creator
             FROM jobs j LEFT JOIN users u ON u.id = j.created_by WHERE j.type = ? ORDER BY j.id DESC LIMIT ?',
            [$type, $limit]
        );
    }

    /** @return list<array<string,mixed>> job terbaru bertipe $type milik satu kelas (payload.course_id) */
    public function recentForCourse(string $type, int $courseId, int $limit = 10): array
    {
        return $this->db->all(
            "SELECT j.id, j.status, j.progress, j.created_at, j.finished_at, j.payload->>'original_name' AS original_name, u.name AS creator
             FROM jobs j LEFT JOIN users u ON u.id = j.created_by
             WHERE j.type = ? AND j.payload->>'course_id' = ? ORDER BY j.id DESC LIMIT ?",
            [$type, (string) $courseId, $limit]
        );
    }
}
