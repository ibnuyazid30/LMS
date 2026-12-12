<?php
declare(strict_types=1);

namespace App\Http;

/**
 * Token CSRF yang ditulis ke halaman disamarkan dengan pad acak per respons (mitigasi BREACH:
 * HTML terkompresi gzip tidak lagi memuat rahasia yang sama di setiap respons).
 * Bentuk: base64url(pad . (pad XOR token)). Token mentah dari session tetap diterima.
 */
final class Csrf
{
    public static function mask(string $token): string
    {
        $pad = random_bytes(strlen($token));
        return rtrim(strtr(base64_encode($pad . ($pad ^ $token)), '+/', '-_'), '=');
    }

    public static function matches(string $expected, string $given): bool
    {
        if ($expected === '' || $given === '') {
            return false;
        }
        if (hash_equals($expected, $given)) {
            return true;
        }
        $raw = base64_decode(strtr($given, '-_', '+/'), true);
        if ($raw === false || strlen($raw) !== 2 * strlen($expected)) {
            return false;
        }
        $n = strlen($expected);
        return hash_equals($expected, substr($raw, 0, $n) ^ substr($raw, $n));
    }
}
