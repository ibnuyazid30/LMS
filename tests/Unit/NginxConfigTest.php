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
    private static function location(string $name): string
    {
        $conf = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/nginx/dev.conf');
        self::assertSame(1, preg_match('#location ' . preg_quote($name, '#') . ' \{(.*?)\n    \}#s', $conf, $m), "lokasi $name ada");
        return $m[1];
    }

    public function test_private_files_keep_csp_from_php_and_nosniff(): void
    {
        $loc = self::location('/_files/');
        self::assertStringContainsString('internal;', $loc);
        self::assertStringContainsString('add_header Content-Security-Policy $upstream_http_content_security_policy always;', $loc);
        self::assertStringContainsString('add_header X-Content-Type-Options nosniff always;', $loc);
    }
}
