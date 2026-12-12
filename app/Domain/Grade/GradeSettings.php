<?php
declare(strict_types=1);

namespace App\Domain\Grade;

use App\Infra\Db;

/** Pengaturan nilai akhir per kelas (KKM, aturan nilai kosong, tampil ke siswa) dan bobot kolom buku nilai. */
final class GradeSettings
{
    public const DEFAULT_KKM = 75.0;
    public const DEFAULT_WEIGHT = 1.0;
    public const MAX_WEIGHT = 1000.0;

    public function __construct(private Db $db)
    {
    }

    /** @return array{kkm:float,empty_as_zero:bool,show_final:bool} */
    public function get(int $courseId): array
    {
        $r = $this->db->one('SELECT kkm, empty_as_zero, show_final FROM grade_settings WHERE course_id = ?', [$courseId]);
        return [
            'kkm' => $r ? (float) $r['kkm'] : self::DEFAULT_KKM,
            'empty_as_zero' => $r ? (bool) $r['empty_as_zero'] : false,
            'show_final' => $r ? (bool) $r['show_final'] : false,
        ];
    }

    /** @param array{kkm:float,empty_as_zero:bool,show_final:bool} $s */
    public function save(int $courseId, array $s): void
    {
        $this->db->exec(
            'INSERT INTO grade_settings (course_id, kkm, empty_as_zero, show_final) VALUES (?, ?, ?, ?)
             ON CONFLICT (course_id) DO UPDATE SET kkm = EXCLUDED.kkm, empty_as_zero = EXCLUDED.empty_as_zero,
                 show_final = EXCLUDED.show_final, updated_at = now()',
            [$courseId, $s['kkm'], $s['empty_as_zero'], $s['show_final']]
        );
    }

    /** @return array<string,float> "quiz:12" => 3.0 */
    public function weights(int $courseId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT item_type, item_id, weight FROM grade_weights WHERE course_id = ?', [$courseId]) as $r) {
            $out[$r['item_type'] . ':' . $r['item_id']] = (float) $r['weight'];
        }
        return $out;
    }

    /**
     * Ganti semua bobot kelas. Kunci yang tidak ada di $validKeys diabaikan.
     * @param array<string,float> $weights @param list<string> $validKeys
     */
    public function saveWeights(int $courseId, array $weights, array $validKeys): void
    {
        $valid = array_flip($validKeys);
        $this->db->tx(function () use ($courseId, $weights, $valid) {
            $this->db->exec('DELETE FROM grade_weights WHERE course_id = ?', [$courseId]);
            foreach ($weights as $key => $w) {
                if (!isset($valid[$key])) {
                    continue;
                }
                [$type, $id] = explode(':', $key, 2);
                $this->db->exec('INSERT INTO grade_weights (course_id, item_type, item_id, weight) VALUES (?, ?, ?, ?)',
                    [$courseId, $type, (int) $id, $w]);
            }
        });
    }

    /** Hapus bobot satu kolom (dipakai saat kolom manual dihapus). */
    public function forget(int $courseId, string $type, int $itemId): void
    {
        $this->db->exec('DELETE FROM grade_weights WHERE course_id = ? AND item_type = ? AND item_id = ?', [$courseId, $type, $itemId]);
    }
}
