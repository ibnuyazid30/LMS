<?php
declare(strict_types=1);

namespace App\Domain\Material;

use App\Domain\Material\Scorm\ScormManifest;

use App\Domain\Course\CourseItemRepository;
use App\Infra\Config;
use App\Infra\Db;
use App\Infra\Queue;
use App\Infra\Storage\Storage;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Siklus hidup materi: terima unggahan → validasi isi → simpan ke storage → catat di DB.
 * File di storage dihapus SETELAH baris DB-nya terhapus (lebih baik ada file yatim
 * daripada baris DB yang menunjuk ke file yang sudah hilang).
 */
final class MaterialService
{
    public const CONVERTIBLE = ['doc', 'docx', 'ppt', 'pptx', 'odt', 'odp'];

    public function __construct(
        private Db $db,
        private Storage $storage,
        private Queue $queue,
        private Config $config,
        private CourseItemRepository $items,
        private MaterialRepository $materials,
    ) {
    }

    public function maxBytes(): int
    {
        return max(1, $this->config->int('UPLOAD_MAX_MB', 50)) * 1024 * 1024;
    }

    /** @param array{title:string,description?:string,visible?:bool} $meta */
    public function createDocument(int $courseId, int $sectionId, array $meta, UploadedFileInterface $file, int $userId): int
    {
        $tmp = $this->receive($file);
        try {
            $info = UploadValidator::document($tmp, (string) $file->getClientFilename(), $this->maxBytes());
            $fileId = $this->storeFile($tmp, $info, (string) $file->getClientFilename(), $userId);
        } finally {
            @unlink($tmp);
        }
        $convert = in_array($info['ext'], self::CONVERTIBLE, true);
        $status = !$convert ? 'none' : ($this->conversionEnabled() ? 'pending' : 'unavailable');
        $id = $this->db->tx(function () use ($courseId, $sectionId, $meta, $fileId, $status, $userId, $convert) {
            $id = $this->db->insert('materials', [
                'course_id' => $courseId,
                'title' => $meta['title'],
                'description' => $meta['description'] ?? '',
                'kind' => 'document',
                'file_id' => $fileId,
                'preview_file_id' => $convert ? null : $fileId,
                'conversion_status' => $status,
                'created_by' => $userId,
            ]);
            $this->items->append($courseId, $sectionId, 'material', $id, $meta['visible'] ?? true);
            return $id;
        });
        if ($status === 'pending') {
            $this->queue->push('convert_document', ['material_id' => $id]);
        }
        return $id;
    }

    /** @param array{title:string,description?:string,visible?:bool} $meta */
    public function createHtml(int $courseId, int $sectionId, array $meta, UploadedFileInterface $file, int $userId): int
    {
        [$dir, $entry] = $this->storeHtml($file);
        try {
            return $this->db->tx(function () use ($courseId, $sectionId, $meta, $dir, $entry, $userId) {
                $id = $this->db->insert('materials', [
                    'course_id' => $courseId,
                    'title' => $meta['title'],
                    'description' => $meta['description'] ?? '',
                    'kind' => 'html',
                    'html_dir' => $dir,
                    'html_entry' => $entry,
                    'created_by' => $userId,
                ]);
                $this->items->append($courseId, $sectionId, 'material', $id, $meta['visible'] ?? true);
                return $id;
            });
        } catch (\Throwable $e) {
            $this->storage->deleteDirectory($dir);
            throw $e;
        }
    }

    /**
     * Paket SCORM (.zip berisi imsmanifest.xml). Manifest dibaca SEBELUM ekstrak, jadi paket
     * yang bukan SCORM ditolak tanpa menyentuh penyimpanan.
     * @param array{title:string,description?:string,visible?:bool} $meta
     */
    public function createScorm(int $courseId, int $sectionId, array $meta, UploadedFileInterface $file, int $userId): int
    {
        [$dir, $pkg] = $this->storeScorm($file);
        try {
            return $this->db->tx(function () use ($courseId, $sectionId, $meta, $dir, $pkg, $userId) {
                $id = $this->db->insert('materials', [
                    'course_id' => $courseId,
                    'title' => $meta['title'],
                    'description' => $meta['description'] ?? '',
                    'kind' => 'scorm',
                    'html_dir' => $dir,
                    'html_entry' => $pkg['launch'],
                    'scorm_version' => $pkg['version'],
                    'scorm_launch' => $pkg['launch'],
                    'scorm_query' => $pkg['query'],
                    'created_by' => $userId,
                ]);
                $this->items->append($courseId, $sectionId, 'material', $id, $meta['visible'] ?? true);
                return $id;
            });
        } catch (\Throwable $e) {
            $this->storage->deleteDirectory($dir);
            throw $e;
        }
    }

    /** @param array{title:string,description?:string,visible?:bool} $meta */
    public function update(int $materialId, array $meta): void
    {
        $this->db->tx(function () use ($materialId, $meta) {
            $this->db->exec('UPDATE materials SET title = ?, description = ?, updated_at = now() WHERE id = ?',
                [$meta['title'], $meta['description'] ?? '', $materialId]);
            $this->db->exec('UPDATE course_items SET visible = ? WHERE material_id = ?', [$meta['visible'] ?? true, $materialId]);
        });
    }

    /** Ganti file materi (jenis materi tetap). File lama dihapus setelah yang baru tersimpan. */
    public function replaceFile(int $materialId, UploadedFileInterface $file, int $userId): void
    {
        $m = $this->materials->find($materialId) ?? throw new \DomainException('Materi tidak ditemukan.');
        if ($m['kind'] === 'html') {
            [$dir, $entry] = $this->storeHtml($file);
            $this->db->exec('UPDATE materials SET html_dir = ?, html_entry = ?, updated_at = now() WHERE id = ?', [$dir, $entry, $materialId]);
            $this->storage->deleteDirectory((string) $m['html_dir']);
            return;
        }
        if ($m['kind'] === 'scorm') {
            [$dir, $pkg] = $this->storeScorm($file);
            $this->db->tx(function () use ($materialId, $dir, $pkg) {
                $this->db->exec(
                    'UPDATE materials SET html_dir = ?, html_entry = ?, scorm_version = ?, scorm_launch = ?, scorm_query = ?, updated_at = now() WHERE id = ?',
                    [$dir, $pkg['launch'], $pkg['version'], $pkg['launch'], $pkg['query'], $materialId]
                );
                // Paket baru bisa punya struktur/penilaian lain: jejak lama tidak lagi bermakna.
                $this->db->exec('DELETE FROM scorm_tracks WHERE material_id = ?', [$materialId]);
            });
            $this->storage->deleteDirectory((string) $m['html_dir']);
            return;
        }
        $tmp = $this->receive($file);
        try {
            $info = UploadValidator::document($tmp, (string) $file->getClientFilename(), $this->maxBytes());
            $fileId = $this->storeFile($tmp, $info, (string) $file->getClientFilename(), $userId);
        } finally {
            @unlink($tmp);
        }
        $convert = in_array($info['ext'], self::CONVERTIBLE, true);
        $status = !$convert ? 'none' : ($this->conversionEnabled() ? 'pending' : 'unavailable');
        $old = $this->db->tx(function () use ($materialId, $fileId, $convert, $status, $m) {
            $this->db->exec(
                'UPDATE materials SET file_id = ?, preview_file_id = ?, conversion_status = ?, updated_at = now() WHERE id = ?',
                [$fileId, $convert ? null : $fileId, $status, $materialId]
            );
            return $this->deleteFileRows([(int) $m['file_id'], (int) $m['preview_file_id']]);
        });
        $this->deleteBlobs($old);
        if ($status === 'pending') {
            $this->queue->push('convert_document', ['material_id' => $materialId]);
        }
    }

    public function delete(int $materialId): void
    {
        $this->purge('m.id = ?', [$materialId]);
    }

    public function deleteForSection(int $sectionId): void
    {
        $this->purge('m.id IN (SELECT material_id FROM course_items WHERE section_id = ? AND material_id IS NOT NULL)', [$sectionId]);
    }

    public function deleteForCourse(int $courseId): void
    {
        $this->purge('m.course_id = ?', [$courseId]);
    }

    // ------------------------------------------------------------------

    /** @param list<mixed> $params */
    private function purge(string $where, array $params): void
    {
        $blobs = $this->db->tx(function () use ($where, $params) {
            $rows = $this->db->all("SELECT m.id, m.file_id, m.preview_file_id, m.html_dir FROM materials m WHERE $where", $params);
            if ($rows === []) {
                return [];
            }
            $ids = array_map(fn ($r) => (int) $r['id'], $rows);
            $this->db->exec('DELETE FROM materials WHERE id IN (' . Db::placeholders(count($ids)) . ')', $ids);
            $fileIds = [];
            $dirs = [];
            foreach ($rows as $r) {
                $fileIds[] = (int) $r['file_id'];
                $fileIds[] = (int) $r['preview_file_id'];
                if ($r['html_dir']) {
                    $dirs[] = 'dir:' . $r['html_dir'];
                }
            }
            return [...$this->deleteFileRows($fileIds), ...$dirs];
        });
        $this->deleteBlobs($blobs);
    }

    /**
     * @param list<int> $fileIds
     * @return list<string> storage key yang harus dihapus
     */
    private function deleteFileRows(array $fileIds): array
    {
        $fileIds = array_values(array_unique(array_filter($fileIds)));
        if ($fileIds === []) {
            return [];
        }
        $keys = $this->db->all('DELETE FROM files WHERE id IN (' . Db::placeholders(count($fileIds)) . ') RETURNING storage_key', $fileIds);
        return array_column($keys, 'storage_key');
    }

    /** @param list<string> $blobs */
    private function deleteBlobs(array $blobs): void
    {
        foreach ($blobs as $b) {
            try {
                str_starts_with($b, 'dir:') ? $this->storage->deleteDirectory(substr($b, 4)) : $this->storage->delete($b);
            } catch (\Throwable $e) {
                error_log("Gagal menghapus file storage $b: " . $e->getMessage());
            }
        }
    }

    /** @param array{ext:string,mime:string} $info */
    private function storeFile(string $tmp, array $info, string $originalName, int $userId): int
    {
        $key = $this->storage->newKey($info['ext']);
        $this->storage->putFile($key, $tmp);
        try {
            return $this->db->insert('files', [
                'storage_key' => $key,
                'sha256' => hash_file('sha256', $tmp),
                'mime' => $info['mime'],
                'size' => filesize($tmp),
                'original_name' => mb_substr(basename(str_replace('\\', '/', $originalName)), 0, 255),
                'created_by' => $userId,
            ]);
        } catch (\Throwable $e) {
            $this->storage->delete($key);
            throw $e;
        }
    }

    /** @return array{0:string,1:string} [html_dir, html_entry] */
    private function storeHtml(UploadedFileInterface $file): array
    {
        $tmp = $this->receive($file);
        $dir = 'html/' . bin2hex(random_bytes(16));
        try {
            $type = UploadValidator::htmlPackage($tmp, (string) $file->getClientFilename(), $this->maxBytes());
            if ($type === 'html') {
                $this->storage->putFile("$dir/index.html", $tmp);
                return [$dir, 'index.html'];
            }
            $result = (new ZipExtractor())->extract($tmp, fn (string $rel, string $path) => $this->storage->putFile("$dir/$rel", $path));
            return [$dir, $result['entry']];
        } catch (\Throwable $e) {
            $this->storage->deleteDirectory($dir);
            throw $e;
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array{0:string,1:array{version:string,base:string,launch:string,query:string}} [html_dir, manifest] */
    private function storeScorm(UploadedFileInterface $file): array
    {
        $tmp = $this->receive($file);
        $dir = 'scorm/' . bin2hex(random_bytes(16));
        try {
            if (UploadValidator::htmlPackage($tmp, (string) $file->getClientFilename(), $this->maxBytes()) !== 'zip') {
                throw new \DomainException('Paket SCORM harus berupa file .zip.');
            }
            $pkg = ScormManifest::fromZip($tmp);
            $stored = [];
            (new ZipExtractor())->extract($tmp, function (string $rel, string $path) use ($dir, &$stored) {
                $this->storage->putFile("$dir/$rel", $path);
                $stored[$rel] = true;
            }, requireIndex: false);
            if (!isset($stored[$pkg['launch']])) {
                throw new \DomainException("File pembuka {$pkg['launch']} yang disebut di imsmanifest.xml tidak ada di dalam paket.");
            }
            return [$dir, $pkg];
        } catch (\Throwable $e) {
            $this->storage->deleteDirectory($dir);
            throw $e;
        } finally {
            @unlink($tmp);
        }
    }

    /** Pindahkan file unggahan ke path sementara; error unggahan PHP jadi pesan yang jelas. */
    private function receive(UploadedFileInterface $file): string
    {
        $limit = UploadValidator::maxBytesLabel($this->maxBytes());
        match ($file->getError()) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw new \DomainException("File terlalu besar (maksimal $limit)."),
            UPLOAD_ERR_NO_FILE => throw new \DomainException('Pilih file untuk diunggah.'),
            UPLOAD_ERR_PARTIAL => throw new \DomainException('Unggahan terputus. Silakan coba lagi.'),
            default => throw new \RuntimeException('Unggahan gagal (kode ' . $file->getError() . ').'),
        };
        $tmp = tempnam(sys_get_temp_dir(), 'lmsup');
        @unlink($tmp);
        $file->moveTo($tmp);
        return $tmp;
    }

    private function conversionEnabled(): bool
    {
        return strtolower((string) $this->config->get('OFFICE_CONVERT', 'auto')) !== 'off';
    }
}
