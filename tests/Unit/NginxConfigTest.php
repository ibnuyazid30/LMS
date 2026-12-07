<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Saat PHP menjawab dengan X-Accel-Redirect, nginx hanya meneruskan sebagian header
 * (Content-Type, Content-Disposition, Cache-Control, ...). Header keamanan untuk file
 * privat harus ditambahkan di lokasi internal /_files/.
 */
final class NginxConfigTest extends TestCase
{
    private static function conf(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/nginx/' . $file);
    }

    private static function location(string $name, string $file = 'dev.conf'): string
    {
        $conf = self::conf($file);
        self::assertSame(1, preg_match('#location ' . preg_quote($name, '#') . ' \{(.*?)\n    \}#s', $conf, $m), "lokasi $name ada");
        return $m[1];
    }

    /** @return list<array{string}> */
    public static function files(): array
    {
        return [['dev.conf'], ['production.conf']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('files')]
    public function test_private_files_keep_csp_from_php_and_nosniff(string $file): void
    {
        $loc = self::location('/_files/', $file);
        self::assertStringContainsString('internal;', $loc);
        self::assertStringContainsString('add_header Content-Security-Policy $upstream_http_content_security_policy always;', $loc);
        self::assertStringContainsString('add_header X-Content-Type-Options nosniff always;', $loc);
    }

    public function test_hsts_on_every_https_location_with_headers(): void
    {
        // add_header di dalam location menimpa add_header milik server, jadi HSTS harus diulang.
        $conf = self::conf('production.conf');
        self::assertSame(1, preg_match('~server \{\s*(?:#[^\n]*\n\s*)*listen 443(.*)\n\}~s', $conf, $m));
        self::assertGreaterThan(0, preg_match_all('#\n    location ([^{]+)\{([^}]*)\}#', $m[1], $locs, PREG_SET_ORDER));
        $missing = [];
        foreach ($locs as [, $name, $body]) {
            if (str_contains($body, 'add_header') && !str_contains($body, 'Strict-Transport-Security')) {
                $missing[] = trim($name);
            }
        }
        self::assertSame([], $missing);
    }

    public function test_production_http_server_serves_acme_challenge_before_redirect(): void
    {
        // Perpanjangan sertifikat Let's Encrypt (webroot) memanggil http://.../.well-known/acme-challenge/
        // Redirect ke HTTPS + `location ~ /\.` (deny) akan membuat perpanjangan gagal dan sertifikat kedaluwarsa.
        self::assertSame(1, preg_match('#server \{\s*listen 80;(.*?)\n\}#s', self::conf('production.conf'), $m), 'server port 80 ada');
        self::assertStringContainsString('location ^~ /.well-known/acme-challenge/ {', $m[1]);
        self::assertStringNotContainsString("\n    return 301", $m[1], 'redirect di dalam location /, bukan di level server');
    }
}
