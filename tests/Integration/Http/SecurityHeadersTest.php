<?php
declare(strict_types=1);

namespace Tests\Integration\Http;

use Tests\Support\HttpTestCase;

final class SecurityHeadersTest extends HttpTestCase
{
    public function test_html_response_has_security_headers(): void
    {
        $r = $this->get('/login');
        self::assertStringContainsString("default-src 'self'", $r->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString("object-src 'none'", $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('SAMEORIGIN', $r->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('strict-origin-when-cross-origin', $r->getHeaderLine('Referrer-Policy'));
    }

    public function test_error_pages_also_have_headers(): void
    {
        $r = $this->get('/tidak-ada');
        self::assertSame('SAMEORIGIN', $r->getHeaderLine('X-Frame-Options'));
    }

    public function test_dynamic_pages_are_not_cached(): void
    {
        $r = $this->get('/login');
        self::assertStringContainsString('no-store', $r->getHeaderLine('Cache-Control'));
    }
}
