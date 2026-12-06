<?php
declare(strict_types=1);

namespace App\Infra;

/** Log audit untuk aksi penting (perubahan nilai, hapus kelas, impor, reset password, ...). */
final class Audit
{
    private ?string $ip = null;

    public function __construct(private Db $db)
    {
    }

    /** IP request saat ini, diisi oleh AuthMiddleware. */
    public function setIp(?string $ip): void
    {
        $this->ip = $ip;
    }

    /** @param array<string,mixed> $data */
    public function log(?int $actorId, string $action, string $entityType, ?int $entityId, array $data = []): void
    {
        $this->db->insert('audit_logs', [
            'user_id' => $actorId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'data' => $data,
            'ip' => $this->ip,
        ]);
    }
}
