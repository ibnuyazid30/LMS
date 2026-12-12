<?php
declare(strict_types=1);

namespace App\Domain\Material\Scorm;

use App\Infra\Db;

/**
 * Jejak SCORM per siswa: menerima data CMI dari API di dalam paket, menyimpan status,
 * nilai (0–100), posisi terakhir dan suspend_data, serta menyiapkan CMI awal saat peluncuran.
 */
final class ScormTracker
{
    public const MAX_KEYS = 500;
    public const MAX_SUSPEND_BYTES = 65536;
    public const MAX_VALUE_BYTES = 4096;
    public const MAX_PAYLOAD_BYTES = 131072;
    /** Batas elemen tersimpan per siswa; bila terlampaui, data interaksi (paling boros) dibuang dulu. */
    private const MAX_STORED_KEYS = 2000;
    /** Satu sesi dihitung paling lama 24 jam (melindungi total waktu dari nilai ngawur). */
    private const MAX_SESSION_SEC = 86400;

    private const FINISHED = ['passed', 'completed', 'failed'];

    public const LABELS = [
        'not attempted' => 'Belum dibuka',
        'incomplete' => 'Sedang dikerjakan',
        'browsed' => 'Sedang dikerjakan',
        'completed' => 'Selesai',
        'passed' => 'Lulus',
        'failed' => 'Tidak lulus',
    ];

    public function __construct(private Db $db)
    {
    }

    public static function label(?string $status): string
    {
        return self::LABELS[$status ?? 'not attempted'] ?? 'Sedang dikerjakan';
    }

    /** @return array<string,mixed>|null */
    public function find(int $materialId, int $userId): ?array
    {
        return $this->db->one('SELECT status, best_grade, total_time_sec, updated_at FROM scorm_tracks WHERE material_id = ? AND user_id = ?',
            [$materialId, $userId]);
    }

    /**
     * Semua siswa kelas beserta jejaknya pada paket (yang belum membuka tetap tercantum).
     * @return list<array{user_id:int,name:string,username:string,status:string,label:string,best_grade:?float,time:string,updated_at:?string}>
     */
    public function report(int $materialId, int $courseId): array
    {
        return array_map(static fn ($r) => [
            'user_id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'username' => (string) $r['username'],
            'status' => (string) ($r['status'] ?? 'not attempted'),
            'label' => self::label($r['status'] ?? null),
            'best_grade' => $r['best_grade'] === null ? null : (float) $r['best_grade'],
            'time' => $r['status'] === null ? '–' : self::duration((int) $r['total_time_sec']),
            'updated_at' => $r['updated_at'],
        ], $this->db->all(
            "SELECT u.id, u.name, u.username, t.status, t.best_grade, t.total_time_sec, t.updated_at
             FROM course_members cm
             JOIN users u ON u.id = cm.user_id
             LEFT JOIN scorm_tracks t ON t.user_id = u.id AND t.material_id = ?
             WHERE cm.course_id = ? AND cm.role = 'student'
             ORDER BY lower(u.name), u.username, u.id",
            [$materialId, $courseId]
        ));
    }

    /** Lama belajar: "N mnt", atau "N jam M mnt" bila ≥ 60 menit. */
    public static function duration(int $seconds): string
    {
        $min = intdiv(max(0, $seconds), 60);
        return $min < 60 ? "$min mnt" : sprintf('%d jam %d mnt', intdiv($min, 60), $min % 60);
    }

    /**
     * Data CMI awal untuk peluncuran: elemen tersimpan + identitas siswa + entry/credit/total_time.
     * @param array<string,mixed> $material @param array<string,mixed> $user
     * @return array<string,string>
     */
    public function boot(array $material, array $user): array
    {
        $version = (string) $material['scorm_version'];
        $t = $this->db->one('SELECT cmi, suspend_data, total_time_sec FROM scorm_tracks WHERE material_id = ? AND user_id = ?',
            [(int) $material['id'], (int) $user['id']]);
        $cmi = $t ? (array) json_decode((string) $t['cmi'], true) : [];
        $suspend = $t ? (string) $t['suspend_data'] : '';
        $total = $t ? (int) $t['total_time_sec'] : 0;
        $entry = $suspend !== '' ? 'resume' : 'ab-initio';
        if ($version === '2004') {
            return array_merge(['cmi.completion_status' => 'unknown', 'cmi.success_status' => 'unknown', 'cmi.location' => ''], $cmi, [
                    'cmi.learner_id' => (string) $user['username'],
                    'cmi.learner_name' => (string) $user['name'],
                    'cmi.entry' => $entry,
                    'cmi.credit' => 'credit',
                    'cmi.mode' => 'normal',
                    'cmi.total_time' => sprintf('PT%dH%dM%dS', intdiv($total, 3600), intdiv($total % 3600, 60), $total % 60),
                    'cmi.suspend_data' => $suspend,
                ]);
        }
        return array_merge(['cmi.core.lesson_status' => 'not attempted', 'cmi.core.lesson_location' => ''], $cmi, [
                'cmi.core.student_id' => (string) $user['username'],
                'cmi.core.student_name' => (string) $user['name'],
                'cmi.core.entry' => $entry,
                'cmi.core.credit' => 'credit',
                'cmi.core.lesson_mode' => 'normal',
                'cmi.core.total_time' => sprintf('%04d:%02d:%02d', min(9999, intdiv($total, 3600)), intdiv($total % 3600, 60), $total % 60),
                'cmi.suspend_data' => $suspend,
            ]);
    }

    /**
     * Simpan elemen CMI yang berubah. `finish` (LMSFinish/Terminate) menambahkan session_time ke total.
     * @param array<mixed> $cmi
     * @return array{status:string,grade:?float}
     * @throws \DomainException data tidak valid (→ 422)
     */
    public function commit(int $materialId, int $userId, string $version, array $cmi, bool $finish): array
    {
        $in = self::validate($cmi);
        $suspendKey = 'cmi.suspend_data';
        $sessionKey = $version === '2004' ? 'cmi.session_time' : 'cmi.core.session_time';
        $session = isset($in[$sessionKey]) ? min(self::MAX_SESSION_SEC, self::seconds($in[$sessionKey])) : 0;
        $suspend = $in[$suspendKey] ?? null;
        // Elemen yang diisi LMS sendiri saat peluncuran tidak disimpan dari klien.
        foreach ([$suspendKey, $sessionKey, 'cmi.core.student_id', 'cmi.core.student_name', 'cmi.core.entry', 'cmi.core.credit',
            'cmi.core.lesson_mode', 'cmi.core.total_time', 'cmi.learner_id', 'cmi.learner_name', 'cmi.entry', 'cmi.credit',
            'cmi.mode', 'cmi.total_time'] as $k) {
            unset($in[$k]);
        }

        return $this->db->tx(function () use ($materialId, $userId, $version, $in, $finish, $session, $suspend) {
            $this->db->exec('INSERT INTO scorm_tracks (material_id, user_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$materialId, $userId]);
            $old = $this->db->one('SELECT status, best_grade, cmi FROM scorm_tracks WHERE material_id = ? AND user_id = ? FOR UPDATE',
                [$materialId, $userId]);
            $merged = array_merge((array) json_decode((string) $old['cmi'], true), $in);
            if (count($merged) > self::MAX_STORED_KEYS) {
                $merged = array_filter($merged, static fn ($k) => !str_starts_with((string) $k, 'cmi.interactions.'), ARRAY_FILTER_USE_KEY);
                if (count($merged) > self::MAX_STORED_KEYS) {
                    throw new \DomainException('Data SCORM terlalu banyak.');
                }
            }
            $status = self::status($merged, $version);
            $oldStatus = (string) $old['status'];
            if (in_array($oldStatus, self::FINISHED, true)
                && (!in_array($status, self::FINISHED, true) || ($oldStatus === 'passed' && $status === 'failed'))) {
                $status = $oldStatus; // status selesai tidak mundur; "Lulus" tidak turun jadi "Tidak lulus"
            }
            $grade = self::grade($merged, $version);
            $best = $old['best_grade'] === null ? $grade : ($grade === null ? (float) $old['best_grade'] : max((float) $old['best_grade'], $grade));
            $p = $version === '2004' ? 'cmi.score.' : 'cmi.core.score.';
            $num = static fn (string $k) => self::num($merged[$k] ?? null);
            $this->db->exec(
                'UPDATE scorm_tracks SET status = ?, score_raw = ?, score_min = ?, score_max = ?, score_scaled = ?, best_grade = ?,
                    total_time_sec = total_time_sec + ?, location = ?, suspend_data = COALESCE(?, suspend_data), cmi = ?::jsonb, updated_at = now()
                 WHERE material_id = ? AND user_id = ?',
                [$status, $num($p . 'raw'), $num($p . 'min'), $num($p . 'max'), $version === '2004' ? $num('cmi.score.scaled') : null, $best,
                    $finish ? $session : 0, (string) ($merged[$version === '2004' ? 'cmi.location' : 'cmi.core.lesson_location'] ?? ''),
                    $suspend, json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR), $materialId, $userId]
            );
            return ['status' => $status, 'grade' => $best];
        });
    }

    /**
     * @param array<mixed> $cmi
     * @return array<string,string>
     */
    private static function validate(array $cmi): array
    {
        if (count($cmi) > self::MAX_KEYS) {
            throw new \DomainException('Terlalu banyak elemen data SCORM dalam satu kiriman.');
        }
        $out = [];
        foreach ($cmi as $k => $v) {
            $k = (string) $k;
            if (!preg_match('/^cmi\.[A-Za-z0-9_.]+$/', $k) || strlen($k) > 255) {
                throw new \DomainException('Nama elemen data SCORM tidak valid.');
            }
            if (is_bool($v)) {
                $v = $v ? 'true' : 'false';
            } elseif (is_int($v) || is_float($v)) {
                $v = (string) $v;
            } elseif (!is_string($v)) {
                throw new \DomainException('Nilai elemen data SCORM tidak valid.');
            }
            $limit = $k === 'cmi.suspend_data' ? self::MAX_SUSPEND_BYTES : self::MAX_VALUE_BYTES;
            if (strlen($v) > $limit || !mb_check_encoding($v, 'UTF-8') || str_contains($v, "\0")) {
                throw new \DomainException('Nilai elemen data SCORM terlalu panjang atau tidak valid.');
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /** Nilai 0–100 dari skor yang dilaporkan paket; null bila paket tidak melaporkan skor. */
    public static function grade(array $cmi, string $version): ?float
    {
        $p = $version === '2004' ? 'cmi.score.' : 'cmi.core.score.';
        $scaled = self::num($cmi[$p . 'scaled'] ?? null);
        if ($version === '2004' && $scaled !== null) {
            return self::clamp($scaled * 100);
        }
        $raw = self::num($cmi[$p . 'raw'] ?? null);
        if ($raw === null) {
            return null;
        }
        $min = self::num($cmi[$p . 'min'] ?? null) ?? 0.0;
        $max = self::num($cmi[$p . 'max'] ?? null) ?? 100.0;
        if ($max <= $min) {
            return self::clamp($raw);
        }
        return self::clamp(($raw - $min) / ($max - $min) * 100);
    }

    /** Status ringkas: passed, failed, completed, incomplete, browsed, atau not attempted. */
    public static function status(array $cmi, string $version): string
    {
        if ($version === '2004') {
            $success = (string) ($cmi['cmi.success_status'] ?? '');
            if ($success === 'passed' || $success === 'failed') {
                return $success;
            }
            $completion = (string) ($cmi['cmi.completion_status'] ?? '');
            return in_array($completion, ['completed', 'incomplete', 'not attempted'], true) ? $completion : 'incomplete';
        }
        $status = (string) ($cmi['cmi.core.lesson_status'] ?? '');
        return in_array($status, ['passed', 'failed', 'completed', 'incomplete', 'browsed', 'not attempted'], true) ? $status : 'incomplete';
    }

    /** Durasi SCORM 1.2 (HHHH:MM:SS.SS) atau ISO 8601 (PT1H2M3.5S) → detik (dibulatkan ke bawah); format lain → 0. */
    public static function seconds(string $duration): int
    {
        $d = trim($duration);
        if (preg_match('/^(\d{1,4}):([0-5]?\d):([0-5]?\d)(?:\.\d{1,2})?$/', $d, $m)) {
            return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
        }
        if ($d !== 'P' && $d !== 'PT' && !str_ends_with($d, 'T')
            && preg_match('/^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?)?$/', $d, $m)) {
            $parts = array_map(static fn ($v) => (float) $v, array_pad(array_slice($m, 1), 6, '0'));
            [$y, $mo, $day, $h, $mi, $s] = $parts;
            $total = $y * 31536000 + $mo * 2592000 + $day * 86400 + $h * 3600 + $mi * 60 + $s;
            return $total > PHP_INT_MAX / 2 ? 0 : (int) floor($total);
        }
        return 0;
    }

    private static function num(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return is_finite((float) $v) ? (float) $v : null;
        }
        if (is_string($v) && is_numeric(trim($v))) {
            $f = (float) trim($v);
            return is_finite($f) ? $f : null;
        }
        return null;
    }

    private static function clamp(float $v): float
    {
        return round(max(0.0, min(100.0, $v)), 2);
    }
}
