<?php
declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Menentukan IP klien. X-Forwarded-For hanya dipercaya jika REMOTE_ADDR adalah proxy tepercaya
 * (TRUSTED_PROXIES, daftar IP/CIDR dipisah koma).
 */
final class ClientIp
{
    /** @param list<string> $trusted */
    public static function resolve(ServerRequestInterface $request, array $trusted): string
    {
        $remote = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '0.0.0.0');
        if ($trusted === [] || !self::inList($remote, $trusted)) {
            return $remote;
        }
        $chain = array_reverse(array_filter(array_map('trim', explode(',', $request->getHeaderLine('X-Forwarded-For')))));
        foreach ($chain as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) && !self::inList($ip, $trusted)) {
                return $ip;
            }
        }
        return $remote;
    }

    /** @param list<string> $list */
    public static function inList(string $ip, array $list): bool
    {
        foreach ($list as $entry) {
            if (self::matches($ip, trim($entry))) {
                return true;
            }
        }
        return false;
    }

    public static function matches(string $ip, string $cidr): bool
    {
        if ($cidr === '') {
            return false;
        }
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$subnet, $bits] = explode('/', $cidr, 2);
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $rem)) & 0xFF);
        return (($ipBin[$bytes] & $mask) === ($subBin[$bytes] & $mask));
    }
}
