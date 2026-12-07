<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

/** Validasi & normalisasi form pengaturan kuis (murni, tanpa DB). */
final class QuizSettings
{
    public const GRADE_METHODS = ['highest' => 'Nilai tertinggi', 'average' => 'Rata-rata', 'first' => 'Percobaan pertama', 'last' => 'Percobaan terakhir'];
    public const TAB_POLICIES = ['off' => 'Tidak dipantau', 'log' => 'Catat saja', 'warn' => 'Catat dan beri peringatan', 'autosubmit' => 'Kirim otomatis setelah batas'];
    public const REVIEW_KEYS = ['responses', 'marks', 'correct', 'feedback'];
    public const DEFAULT_REVIEW = [
        'after_submit' => ['responses' => true, 'marks' => true, 'correct' => false, 'feedback' => false],
        'after_close' => ['responses' => true, 'marks' => true, 'correct' => true, 'feedback' => true],
    ];

    /** @return array{settings: array<string,mixed>, errors: array<string,string>} */
    public static function fromForm(array $in, \DateTimeZone $tz): array
    {
        $e = [];
        $str = fn (string $k) => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        $int = fn (string $k, int $default = 0) => preg_match('/^-?\d+$/', $str($k)) ? (int) $str($k) : ($str($k) === '' ? $default : null);
        $bool = fn (string $k) => !empty($in[$k]);

        $title = mb_substr($str('title'), 0, 255);
        if ($title === '') {
            $e['title'] = 'Judul kuis wajib diisi.';
        }
        $open = self::time($str('time_open'), $tz);
        $close = self::time($str('time_close'), $tz);
        if ($open === false) {
            $e['time_open'] = 'Waktu buka tidak valid.';
        }
        if ($close === false) {
            $e['time_close'] = 'Waktu tutup tidak valid.';
        } elseif ($open instanceof \DateTimeImmutable && $close instanceof \DateTimeImmutable && $close <= $open) {
            $e['time_close'] = 'Waktu tutup harus setelah waktu buka.';
        }
        $limit = $int('time_limit_min');
        if ($limit === null || $limit < 0 || $limit > 10080) {
            $e['time_limit_min'] = 'Batas waktu harus 0–10080 menit (0 = tanpa batas).';
        }
        $attempts = $int('attempts_allowed');
        if ($attempts === null || $attempts < 0 || $attempts > 100) {
            $e['attempts_allowed'] = 'Jumlah percobaan harus 0–100 (0 = tak terbatas).';
        }
        $method = $str('grade_method') ?: 'highest';
        if (!isset(self::GRADE_METHODS[$method])) {
            $e['grade_method'] = 'Metode penilaian tidak valid.';
        }
        $perPage = $int('questions_per_page', 1);
        if ($perPage === null || $perPage < 0 || $perPage > 50) {
            $e['questions_per_page'] = 'Soal per halaman harus 0–50 (0 = semua di satu halaman).';
        }
        $maxGrade = is_numeric($str('max_grade')) ? (float) $str('max_grade') : null;
        if ($maxGrade === null || $maxGrade <= 0 || $maxGrade > 10000) {
            $e['max_grade'] = 'Nilai maksimum harus lebih dari 0.';
        }
        $policy = $str('tab_policy') ?: 'log';
        if (!isset(self::TAB_POLICIES[$policy])) {
            $e['tab_policy'] = 'Kebijakan pindah tab tidak valid.';
        }
        $tabLimit = $int('tab_limit', 3);
        if ($tabLimit === null || $tabLimit < 1 || $tabLimit > 50) {
            $e['tab_limit'] = 'Batas pindah tab harus 1–50.';
        }
        $subnets = array_values(array_filter(array_map('trim', preg_split('/[,\r\n]+/', $str('ip_subnets')) ?: []), fn ($s) => $s !== ''));
        foreach ($subnets as $s) {
            if (!self::validSubnet($s)) {
                $e['ip_subnets'] = "Alamat/subnet IP tidak valid: $s";
                break;
            }
        }
        $password = !empty($in['clear_password']) ? '' : (is_string($in['password'] ?? null) && $in['password'] !== '' ? $in['password'] : null);

        return ['errors' => $e, 'settings' => [
            'title' => $title,
            'intro' => is_string($in['intro'] ?? null) ? $in['intro'] : '',
            'time_open' => $open ?: null,
            'time_close' => $close ?: null,
            'time_limit_sec' => $limit ? $limit * 60 : null,
            'attempts_allowed' => (int) $attempts,
            'grade_method' => $method,
            'shuffle_questions' => $bool('shuffle_questions'),
            'shuffle_answers' => $bool('shuffle_answers'),
            'questions_per_page' => (int) $perPage,
            'max_grade' => (float) $maxGrade,
            'password' => $password,
            'ip_subnets' => implode(', ', $subnets),
            'tab_policy' => $policy,
            'tab_limit' => (int) $tabLimit,
            'review_options' => self::review($in['review'] ?? null),
        ]];
    }

    /** Baris DB → nilai form. */
    public static function toForm(array $row, \DateTimeZone $tz): array
    {
        $local = fn ($v) => $v ? (new \DateTimeImmutable((string) $v))->setTimezone($tz)->format('Y-m-d\TH:i') : '';
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 5, '.', ''), '0'), '.');
        $review = is_array($row['review_options'] ?? null) ? $row['review_options'] : self::DEFAULT_REVIEW;
        return [
            'title' => (string) $row['title'],
            'intro' => (string) ($row['intro'] ?? ''),
            'time_open' => $local($row['time_open'] ?? null),
            'time_close' => $local($row['time_close'] ?? null),
            'time_limit_min' => (string) intdiv((int) ($row['time_limit_sec'] ?? 0), 60),
            'attempts_allowed' => (string) (int) $row['attempts_allowed'],
            'grade_method' => (string) $row['grade_method'],
            'shuffle_questions' => (bool) $row['shuffle_questions'],
            'shuffle_answers' => (bool) $row['shuffle_answers'],
            'questions_per_page' => (string) (int) $row['questions_per_page'],
            'max_grade' => $num($row['max_grade']),
            'ip_subnets' => (string) ($row['ip_subnets'] ?? ''),
            'tab_policy' => (string) $row['tab_policy'],
            'tab_limit' => (string) (int) $row['tab_limit'],
            'review' => $review,
            'has_password' => !empty($row['password_hash']),
        ];
    }

    private static function time(string $v, \DateTimeZone $tz): \DateTimeImmutable|false|null
    {
        if ($v === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $v, $tz) ?: \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $v, $tz);
        return $d ?: false;
    }

    private static function validSubnet(string $s): bool
    {
        [$ip, $bits] = str_contains($s, '/') ? explode('/', $s, 2) : [$s, null];
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        return ctype_digit($bits) && (int) $bits <= strlen($bin) * 8;
    }

    private static function review(mixed $in): array
    {
        if (!is_array($in)) {
            return self::DEFAULT_REVIEW;
        }
        $out = [];
        foreach (array_keys(self::DEFAULT_REVIEW) as $when) {
            foreach (self::REVIEW_KEYS as $k) {
                $out[$when][$k] = is_array($in[$when] ?? null) && !empty($in[$when][$k]);
            }
        }
        return $out;
    }
}
