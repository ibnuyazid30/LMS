<?php
declare(strict_types=1);

namespace App\LoadTest;

/**
 * Jawaban deterministik untuk load test. Aturan yang sama ada di loadtest/exam.js, sehingga
 * isi database setelah load test bisa dibandingkan dengan jawaban yang dikirim k6.
 * k = angka di username + nomor slot; draf memakai k + 1.
 */
final class AnswerKey
{
    public static function number(string $username): int
    {
        return preg_match('/(\d+)$/', $username, $m) ? (int) $m[1] : 0;
    }

    /** @param array{slot:int,qtype:string,order?:list<int>} $slot @return array<string,string>|null null = tidak perlu dijawab */
    public static function final(string $username, array $slot): ?array
    {
        return self::response(self::number($username) + (int) $slot['slot'], $slot);
    }

    public static function draft(string $username, array $slot): ?array
    {
        return self::response(self::number($username) + (int) $slot['slot'] + 1, $slot);
    }

    private static function response(int $k, array $slot): ?array
    {
        return match ($slot['qtype']) {
            'multichoice' => ['answer' => (string) ($k % max(1, count($slot['order'] ?? [])))],
            'truefalse' => ['answer' => ['false', 'true'][$k % 2]],
            'shortanswer', 'numerical' => ['answer' => (string) $k],
            'essay' => ['answer' => "Esai $k"],
            default => null,
        };
    }
}
