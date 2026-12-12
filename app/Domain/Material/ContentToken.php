<?php
declare(strict_types=1);

namespace App\Domain\Material;

use App\Infra\Config;

/**
 * URL bertanda tangan untuk konten HTML ber-sandbox di /konten/.
 * Iframe ber-sandbox tidak membawa cookie sesi yang bisa dipercaya (origin opaque),
 * sehingga hak akses dibawa oleh token yang dibuat setelah cek hak akses di halaman materi.
 * Format: /konten/{exp}/{sig}/{dir}/{path}; sig = base64url(HMAC-SHA256(APP_KEY, "dir|exp"))[0..32].
 */
final class ContentToken
{
    public const TTL = 21600; // 6 jam

    public function __construct(private Config $config)
    {
    }

    public function url(string $dir, string $entry, int $ttl = self::TTL): string
    {
        $exp = time() + $ttl;
        $path = implode('/', array_map('rawurlencode', explode('/', $entry)));
        return sprintf('/konten/%d/%s/%s/%s', $exp, $this->sign($dir, $exp), $dir, $path);
    }

    public function verify(string $dir, int $exp, string $sig): bool
    {
        return $exp >= time() && hash_equals($this->sign($dir, $exp), $sig);
    }

    private function sign(string $dir, int $exp): string
    {
        $key = (string) $this->config->get('APP_KEY', '');
        if (strlen($key) < 16) {
            throw new \RuntimeException('APP_KEY belum diisi (minimal 16 karakter).');
        }
        $mac = hash_hmac('sha256', "$dir|$exp", $key, true);
        return substr(rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), 0, 32);
    }
}
