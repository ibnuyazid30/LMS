<?php
declare(strict_types=1);

namespace App\Domain\Question;

use App\Infra\Db;
use App\Infra\Storage\Storage;

/**
 * Penyimpanan soal berversi. Setiap perubahan membuat versi baru (versi lama tetap
 * ada, kelak dirujuk oleh percobaan kuis); questions.current_version_id menunjuk versi terbaru.
 *
 * Semua teks berformat html (dan moodle_auto_format yang berisi tag) disanitasi
 * dengan HTML Purifier SEBELUM disimpan, jadi tampilan cukup mencetaknya apa adanya.
 * Blob file ditulis ke storage lebih dulu; bila transaksi DB gagal, blob dihapus lagi.
 */
final class QuestionService
{
    public function __construct(
        private Db $db,
        private Storage $storage,
        private HtmlSanitizer $sanitizer,
        private QuestionRepository $questions,
    ) {
    }

    /** @param array<string,mixed> $q soal kanonik; files berisi content */
    public function create(int $categoryId, array $q, int $userId): int
    {
        $q = $this->sanitize($q);
        $stored = $this->storeFiles($q['files'] ?? [], $userId);
        try {
            return $this->db->tx(function () use ($categoryId, $q, $userId, $stored) {
                $id = $this->db->insert('questions', [
                    'category_id' => $categoryId, 'hidden' => (bool) $q['hidden'], 'created_by' => $userId ?: null,
                ]);
                $versionId = $this->insertVersion($id, 1, $q, $userId);
                $this->linkFiles($versionId, $stored);
                $this->db->exec('UPDATE questions SET current_version_id = ? WHERE id = ?', [$versionId, $id]);
                return $id;
            });
        } catch (\Throwable $e) {
            $this->deleteBlobs(array_column($stored, 'storage_key'));
            throw $e;
        }
    }

    /**
     * Simpan perubahan sebagai versi baru.
     *
     * @param array<string,mixed> $q soal kanonik; files berisi content (file baru)
     * @param list<array{area:string,name:string}> $keepFiles file versi sebelumnya yang tetap dipakai
     * @return int id versi baru
     */
    public function update(int $questionId, array $q, int $userId, array $keepFiles = []): int
    {
        $q = $this->sanitize($q);
        $stored = $this->storeFiles($q['files'] ?? [], $userId);
        try {
            return $this->db->tx(function () use ($questionId, $q, $userId, $stored, $keepFiles) {
                $row = $this->db->one('SELECT current_version_id FROM questions WHERE id = ? FOR UPDATE', [$questionId])
                    ?? throw new \DomainException('Soal tidak ditemukan.');
                $next = 1 + (int) $this->db->value('SELECT coalesce(max(version), 0) FROM question_versions WHERE question_id = ?', [$questionId]);
                $versionId = $this->insertVersion($questionId, $next, $q, $userId);
                $new = [];
                foreach ($stored as $f) {
                    $new[$f['area'] . "\0" . $f['name']] = true;
                }
                foreach ($keepFiles as $k) {
                    $key = $k['area'] . "\0" . $k['name'];
                    if (isset($new[$key]) || $row['current_version_id'] === null) {
                        continue;
                    }
                    $this->db->exec(
                        'INSERT INTO question_files (question_version_id, file_id, filearea, filename)
                         SELECT ?, file_id, filearea, filename FROM question_files
                         WHERE question_version_id = ? AND filearea = ? AND filename = ?
                         ON CONFLICT DO NOTHING',
                        [$versionId, $row['current_version_id'], $k['area'], $k['name']]
                    );
                }
                $this->linkFiles($versionId, $stored);
                $this->db->exec('UPDATE questions SET current_version_id = ?, hidden = ?, updated_at = now() WHERE id = ?',
                    [$versionId, (bool) $q['hidden'], $questionId]);
                return $versionId;
            });
        } catch (\Throwable $e) {
            $this->deleteBlobs(array_column($stored, 'storage_key'));
            throw $e;
        }
    }

    /**
     * Soal kanonik + id, version_id, version, category_id. files: list<{area,name,file_id}> (tanpa isi).
     *
     * @return array<string,mixed>
     */
    public function load(int $questionId, ?int $versionId = null): array
    {
        $v = $this->db->one(
            'SELECT v.*, q.category_id, q.hidden
             FROM questions q JOIN question_versions v ON v.question_id = q.id
             WHERE q.id = ? AND v.id = coalesce(?, q.current_version_id)',
            [$questionId, $versionId]
        ) ?? throw new \DomainException('Soal tidak ditemukan.');
        $files = $this->db->all(
            'SELECT filearea AS area, filename AS name, file_id FROM question_files WHERE question_version_id = ? ORDER BY filearea, filename',
            [$v['id']]
        );
        return [
            'id' => (int) $questionId,
            'version_id' => (int) $v['id'],
            'version' => (int) $v['version'],
            'category_id' => (int) $v['category_id'],
            'qtype' => $v['qtype'],
            'name' => $v['name'],
            'questiontext' => $v['questiontext'],
            'questiontextformat' => $v['questiontext_format'],
            'generalfeedback' => $v['generalfeedback'],
            'generalfeedbackformat' => $v['generalfeedback_format'],
            'defaultgrade' => (float) $v['defaultgrade'],
            'penalty' => (float) $v['penalty'],
            'hidden' => (bool) $v['hidden'],
            'idnumber' => $v['idnumber'],
            'data' => json_decode((string) $v['data'], true, 512, JSON_THROW_ON_ERROR),
            'files' => array_map(fn ($f) => ['area' => $f['area'], 'name' => $f['name'], 'file_id' => (int) $f['file_id']], $files),
        ];
    }

    /** @param list<int> $ids soal di luar kelas ini diabaikan */
    public function move(int $courseId, array $ids, int $categoryId): int
    {
        if ((new CategoryRepository($this->db))->findInCourse($courseId, $categoryId) === null) {
            throw new \DomainException('Kategori tujuan tidak ditemukan.');
        }
        $ids = self::ints($ids);
        if ($ids === []) {
            return 0;
        }
        return $this->db->exec(
            'UPDATE questions SET category_id = ?, updated_at = now()
             WHERE id IN (' . Db::placeholders(count($ids)) . ')
               AND category_id IN (SELECT id FROM question_categories WHERE course_id = ?)',
            [$categoryId, ...$ids, $courseId]
        );
    }

    /** @param list<int> $ids soal di luar kelas ini diabaikan */
    public function delete(int $courseId, array $ids): int
    {
        return $this->remove($courseId, $ids)['deleted'];
    }

    /**
     * Hapus soal milik kelas. Soal yang masih dipakai kuis ditolak (DomainException menyebut kuisnya);
     * soal yang versinya sudah dikerjakan siswa hanya disembunyikan agar riwayat attempt tetap utuh.
     * @param list<int> $ids
     * @return array{deleted:int, hidden:int}
     */
    public function remove(int $courseId, array $ids): array
    {
        $ids = self::ints($ids);
        if ($ids === []) {
            return ['deleted' => 0, 'hidden' => 0];
        }
        [$count, $keys, $hidden] = $this->db->tx(function () use ($courseId, $ids) {
            $own = array_map('intval', array_column($this->db->all(
                'SELECT q.id FROM questions q JOIN question_categories c ON c.id = q.category_id
                 WHERE c.course_id = ? AND q.id IN (' . Db::placeholders(count($ids)) . ')',
                [$courseId, ...$ids]
            ), 'id'));
            if ($own === []) {
                return [0, [], 0];
            }
            $in = Db::placeholders(count($own));
            $quizzes = array_column($this->db->all(
                "SELECT DISTINCT z.title FROM quiz_slots s JOIN quizzes z ON z.id = s.quiz_id WHERE s.question_id IN ($in) ORDER BY z.title",
                $own
            ), 'title');
            if ($quizzes !== []) {
                throw new \DomainException('Soal masih dipakai di kuis: ' . implode(', ', $quizzes) . '. Keluarkan dari kuis terlebih dahulu.');
            }
            $versions = $this->db->all("SELECT id, question_id FROM question_versions WHERE question_id IN ($in)", $own);
            $used = $versions === [] ? [] : array_map('intval', array_column($this->db->all(
                'SELECT DISTINCT x FROM quiz_attempts a, unnest(a.question_version_ids) x
                 WHERE a.question_version_ids && ?::bigint[] AND x = ANY(?::bigint[])',
                array_fill(0, 2, '{' . implode(',', array_column($versions, 'id')) . '}')
            ), 'x'));
            $keep = array_values(array_unique(array_map(fn ($v) => (int) $v['question_id'], array_filter($versions, fn ($v) => in_array((int) $v['id'], $used, true)))));
            if ($keep !== []) {
                $this->db->exec('UPDATE questions SET hidden = true, updated_at = now() WHERE id IN (' . Db::placeholders(count($keep)) . ')', $keep);
            }
            [$n, $k] = $this->purge(array_values(array_diff($own, $keep)));
            return [$n, $k, count($keep)];
        });
        $this->deleteBlobs($keys);
        return ['deleted' => $count, 'hidden' => $hidden];
    }

    public function deleteForCourse(int $courseId): void
    {
        $keys = $this->db->tx(function () use ($courseId) {
            // Kuis kelas (beserta attempt-nya) dihapus dulu agar slot tidak menahan soal.
            $this->db->exec('DELETE FROM quizzes WHERE course_id = ?', [$courseId]);
            $ids = array_map('intval', array_column($this->db->all(
                'SELECT q.id FROM questions q JOIN question_categories c ON c.id = q.category_id WHERE c.course_id = ?',
                [$courseId]
            ), 'id'));
            return $this->purge($ids)[1];
        });
        $this->deleteBlobs($keys);
    }

    // ------------------------------------------------------------------

    /**
     * Hapus soal beserta semua versinya; baris files yang tak dirujuk lagi ikut dihapus.
     *
     * @param list<int> $ids
     * @return array{0:int,1:list<string>} [jumlah soal, storage key yang harus dihapus]
     */
    private function purge(array $ids): array
    {
        if ($ids === []) {
            return [0, []];
        }
        $in = Db::placeholders(count($ids));
        $fileIds = array_map('intval', array_column($this->db->all(
            "SELECT DISTINCT qf.file_id FROM question_files qf JOIN question_versions v ON v.id = qf.question_version_id
             WHERE v.question_id IN ($in)",
            $ids
        ), 'file_id'));
        $count = $this->db->exec("DELETE FROM questions WHERE id IN ($in)", $ids);
        if ($fileIds === []) {
            return [$count, []];
        }
        $rows = $this->db->all(
            'DELETE FROM files f WHERE f.id IN (' . Db::placeholders(count($fileIds)) . ')
               AND NOT EXISTS (SELECT 1 FROM question_files qf WHERE qf.file_id = f.id)
               AND NOT EXISTS (SELECT 1 FROM materials m WHERE m.file_id = f.id OR m.preview_file_id = f.id)
             RETURNING f.storage_key',
            $fileIds
        );
        return [$count, array_column($rows, 'storage_key')];
    }

    private function insertVersion(int $questionId, int $version, array $q, int $userId): int
    {
        return $this->db->insert('question_versions', [
            'question_id' => $questionId,
            'version' => $version,
            'qtype' => $q['qtype'],
            'name' => mb_substr(trim((string) $q['name']), 0, 255),
            'questiontext' => (string) $q['questiontext'],
            'questiontext_format' => (string) $q['questiontextformat'],
            'generalfeedback' => (string) $q['generalfeedback'],
            'generalfeedback_format' => (string) $q['generalfeedbackformat'],
            'defaultgrade' => self::finite($q['defaultgrade']),
            'penalty' => self::finite($q['penalty']),
            'idnumber' => (string) $q['idnumber'],
            // JSON_PRESERVE_ZERO_FRACTION: fraction 1.0 tetap float setelah dibaca lagi.
            'data' => json_encode((array) $q['data'], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            'created_by' => $userId ?: null,
        ]);
    }

    /**
     * @param list<array{area:string,name:string,content:string}> $files
     * @return list<array{area:string,name:string,file_id:int,storage_key:string}>
     */
    private function storeFiles(array $files, int $userId): array
    {
        $unique = [];
        foreach ($files as $f) {
            if (isset($f['content'])) {
                $unique[$f['area'] . "\0" . $f['name']] = $f;
            }
        }
        $out = [];
        try {
            foreach ($unique as $f) {
                $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
                $key = $this->storage->newKey($ext);
                $this->storage->put($key, $f['content']);
                $out[] = ['area' => $f['area'], 'name' => $f['name'], 'storage_key' => $key, 'content' => $f['content']];
            }
        } catch (\Throwable $e) {
            $this->deleteBlobs(array_column($out, 'storage_key'));
            throw $e;
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        return array_map(fn ($f) => [
            'area' => $f['area'],
            'name' => $f['name'],
            'storage_key' => $f['storage_key'],
            'sha256' => hash('sha256', $f['content']),
            'mime' => $finfo->buffer($f['content']) ?: 'application/octet-stream',
            'size' => strlen($f['content']),
            'created_by' => $userId ?: null,
        ], $out);
    }

    /** Catat baris files + question_files untuk blob yang sudah tersimpan (di dalam transaksi). */
    private function linkFiles(int $versionId, array $stored): void
    {
        foreach ($stored as $f) {
            $fileId = $this->db->insert('files', [
                'storage_key' => $f['storage_key'],
                'sha256' => $f['sha256'],
                'mime' => $f['mime'],
                'size' => $f['size'],
                'original_name' => mb_substr(basename($f['name']), 0, 255),
                'created_by' => $f['created_by'],
            ]);
            $this->db->exec(
                'INSERT INTO question_files (question_version_id, file_id, filearea, filename) VALUES (?, ?, ?, ?)
                 ON CONFLICT (question_version_id, filearea, filename) DO UPDATE SET file_id = EXCLUDED.file_id',
                [$versionId, $fileId, $f['area'], $f['name']]
            );
        }
    }

    /** Sanitasi semua pasangan {text, format} yang ditampilkan sebagai HTML. */
    private function sanitize(array $q): array
    {
        $q['questiontext'] = $this->cleanText((string) $q['questiontext'], (string) $q['questiontextformat']);
        $q['generalfeedback'] = $this->cleanText((string) $q['generalfeedback'], (string) $q['generalfeedbackformat']);
        $q['data'] = $this->sanitizeData((array) $q['data']);
        return $q;
    }

    private function sanitizeData(array $data): array
    {
        if (isset($data['text'], $data['format']) && is_string($data['text']) && is_string($data['format'])) {
            $data['text'] = $this->cleanText($data['text'], $data['format']);
        }
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->sanitizeData($v);
            }
        }
        return $data;
    }

    private function cleanText(string $text, string $format): string
    {
        $isHtml = $format === 'html' || ($format === 'moodle_auto_format' && TextFormatter::looksLikeHtml($text));
        return $isHtml && $text !== '' ? $this->sanitizer->clean($text) : $text;
    }

    /** @param list<string> $keys */
    private function deleteBlobs(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                $this->storage->delete($key);
            } catch (\Throwable $e) {
                error_log("Gagal menghapus file storage $key: " . $e->getMessage());
            }
        }
    }

    private static function finite(mixed $v): float
    {
        $f = (float) $v;
        if (!is_finite($f)) {
            throw new \DomainException('Nilai angka soal tidak valid.');
        }
        return $f;
    }

    /** @return list<int> */
    private static function ints(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), fn ($i) => $i > 0)));
    }
}
