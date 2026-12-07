<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Http\ClientIp;

/** Aturan boleh-tidaknya memulai attempt baru. Mengembalikan pesan penolakan, atau null bila boleh. */
final class AccessRules
{
    public static function check(array $quiz, int $attemptsUsed, string $ip, bool $passwordOk, \DateTimeImmutable $now): ?string
    {
        $tz = $now->getTimezone();
        $fmt = fn (string $v) => (new \DateTimeImmutable($v))->setTimezone($tz)->format('d/m/Y \p\u\k\u\l H.i');
        if (!empty($quiz['time_open']) && $now < new \DateTimeImmutable((string) $quiz['time_open'])) {
            return 'Kuis dibuka pada ' . $fmt((string) $quiz['time_open']) . '.';
        }
        if (!empty($quiz['time_close']) && $now >= new \DateTimeImmutable((string) $quiz['time_close'])) {
            return 'Kuis sudah ditutup pada ' . $fmt((string) $quiz['time_close']) . '.';
        }
        $allowed = (int) ($quiz['attempts_allowed'] ?? 0);
        if ($allowed > 0 && $attemptsUsed >= $allowed) {
            return 'Kesempatan mengerjakan kuis ini sudah habis.';
        }
        $subnets = array_filter(array_map('trim', explode(',', (string) ($quiz['ip_subnets'] ?? ''))));
        if ($subnets !== [] && !ClientIp::inList($ip, $subnets)) {
            return 'Kuis hanya bisa dikerjakan dari jaringan sekolah.';
        }
        if (!empty($quiz['password_hash']) && !$passwordOk) {
            return 'Masukkan kata sandi kuis untuk mulai mengerjakan.';
        }
        return null;
    }
}
