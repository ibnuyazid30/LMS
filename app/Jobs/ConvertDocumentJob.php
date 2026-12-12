<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Material\ConversionTimeout;
use App\Domain\Material\DocumentConverter;
use App\Infra\Db;
use App\Infra\Storage\Storage;
use App\Worker\JobHandler;

/**
 * payload: {material_id:int}. Mengonversi dokumen kantor ke PDF untuk pratinjau.
 * Unduhan file asli tetap berjalan apa pun hasilnya.
 */
final class ConvertDocumentJob implements JobHandler
{
    public function __construct(private Db $db, private Storage $storage, private DocumentConverter $converter)
    {
    }

    public function handle(array $payload): void
    {
        $id = (int) $payload['material_id'];
        $m = $this->db->one(
            'SELECT m.id, m.file_id, m.conversion_status, f.storage_key, f.original_name, f.created_by
             FROM materials m JOIN files f ON f.id = m.file_id WHERE m.id = ?',
            [$id]
        );
        if ($m === null || $m['conversion_status'] !== 'pending') {
            return; // materi dihapus / sudah diproses
        }
        if (!$this->converter->available()) {
            $this->setStatus($id, 'unavailable');
            return;
        }
        $work = sys_get_temp_dir() . '/lms-convert-' . bin2hex(random_bytes(6));
        mkdir("$work/out", 0700, true);
        try {
            $input = "$work/dokumen." . strtolower(pathinfo((string) $m['storage_key'], PATHINFO_EXTENSION));
            $local = $this->storage->toLocal((string) $m['storage_key']);
            rename($local, $input);
            try {
                $pdf = $this->converter->convert($input, "$work/out");
            } catch (ConversionTimeout $e) {
                error_log("Konversi materi $id timeout: " . $e->getMessage());
                $this->setStatus($id, 'failed');
                return;
            }
            if (!is_file($pdf) || (string) file_get_contents($pdf, false, null, 0, 5) !== '%PDF-') {
                error_log("Konversi materi $id menghasilkan file yang bukan PDF.");
                $this->setStatus($id, 'failed');
                return;
            }
            $this->store($m, $pdf);
        } finally {
            exec('rm -rf ' . escapeshellarg($work));
        }
    }

    public function failed(array $payload, \Throwable $error): void
    {
        $this->setStatus((int) $payload['material_id'], 'failed');
    }

    /** @param array<string,mixed> $m */
    private function store(array $m, string $pdf): void
    {
        $key = $this->storage->newKey('pdf');
        $this->storage->putFile($key, $pdf);
        try {
            $saved = $this->db->tx(function () use ($m, $key, $pdf) {
                // File materi bisa saja diganti/dihapus selama konversi berjalan.
                $still = $this->db->value(
                    "SELECT 1 FROM materials WHERE id = ? AND file_id = ? AND conversion_status = 'pending' FOR UPDATE",
                    [$m['id'], $m['file_id']]
                );
                if (!$still) {
                    return false;
                }
                $fileId = $this->db->insert('files', [
                    'storage_key' => $key,
                    'sha256' => hash_file('sha256', $pdf),
                    'mime' => 'application/pdf',
                    'size' => filesize($pdf),
                    'original_name' => pathinfo((string) $m['original_name'], PATHINFO_FILENAME) . '.pdf',
                    'created_by' => $m['created_by'],
                ]);
                $this->db->exec("UPDATE materials SET preview_file_id = ?, conversion_status = 'done', updated_at = now() WHERE id = ?", [$fileId, $m['id']]);
                return true;
            });
        } catch (\Throwable $e) {
            $this->storage->delete($key);
            throw $e;
        }
        if (!$saved) {
            $this->storage->delete($key);
        }
    }

    private function setStatus(int $id, string $status): void
    {
        $this->db->exec("UPDATE materials SET conversion_status = ?, updated_at = now() WHERE id = ? AND conversion_status = 'pending'", [$status, $id]);
    }
}
