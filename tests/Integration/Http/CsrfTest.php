<?php
declare(strict_types=1);

namespace Tests\Integration\Http;

use Tests\Support\HttpTestCase;

final class CsrfTest extends HttpTestCase
{
    public function test_post_without_token_is_rejected_with_419(): void
    {
        $r = $this->post('/login', ['_csrf' => '', 'username' => 'x', 'password' => 'y']);
        self::assertSame(419, $r->getStatusCode());
        self::assertStringContainsString('Sesi kedaluwarsa', $this->body($r));
    }

    public function test_post_with_wrong_token_is_rejected(): void
    {
        $this->csrfToken();
        $r = $this->post('/login', ['_csrf' => 'salah', 'username' => 'x', 'password' => 'y']);
        self::assertSame(419, $r->getStatusCode());
    }

    public function test_post_with_valid_token_passes_csrf(): void
    {
        $r = $this->post('/login', ['username' => 'x', 'password' => 'y']);
        self::assertNotSame(419, $r->getStatusCode());
    }

    public function test_token_accepted_from_header_for_htmx(): void
    {
        $r = $this->request('POST', '/login', ['username' => 'x', 'password' => 'y'], ['X-CSRF-Token' => $this->csrfToken()]);
        self::assertNotSame(419, $r->getStatusCode());
    }

    private function metaToken(): string
    {
        $r = $this->get('/login');
        self::assertSame(200, $r->getStatusCode());
        self::assertSame(1, preg_match('/<meta name="csrf-token" content="([^"]+)"/', $this->body($r), $m));
        return $m[1];
    }

    public function test_get_page_exposes_masked_token_in_meta_tag(): void
    {
        $token = $this->metaToken();
        self::assertNotSame($this->session->get('_csrf'), $token, 'token mentah tidak ditulis ke halaman (BREACH)');
        self::assertTrue(\App\Http\Csrf::matches((string) $this->session->get('_csrf'), $token));
    }

    public function test_rendered_token_differs_per_response_and_is_accepted(): void
    {
        $a = $this->metaToken();
        $b = $this->metaToken();
        self::assertNotSame($a, $b);
        foreach ([$a, $b] as $t) {
            self::assertNotSame(419, $this->post('/login', ['_csrf' => $t, 'username' => 'x', 'password' => 'y'])->getStatusCode());
            self::assertNotSame(419, $this->request('POST', '/login', ['username' => 'x', 'password' => 'y'], ['X-CSRF-Token' => $t])->getStatusCode());
        }
    }

    public function test_raw_session_token_still_accepted(): void
    {
        // Tab yang dibuka sebelum deploy masih memegang token mentah.
        $raw = $this->csrfToken();
        self::assertNotSame(419, $this->post('/login', ['_csrf' => $raw, 'username' => 'x', 'password' => 'y'])->getStatusCode());
    }

    public function test_tampered_masked_token_rejected(): void
    {
        $t = $this->metaToken();
        $mid = intdiv(strlen($t), 2);
        $t[$mid] = $t[$mid] === 'A' ? 'B' : 'A';
        self::assertSame(419, $this->post('/login', ['_csrf' => $t, 'username' => 'x', 'password' => 'y'])->getStatusCode());
        self::assertSame(419, $this->post('/login', ['_csrf' => str_repeat('A', strlen($t)), 'username' => 'x', 'password' => 'y'])->getStatusCode());
    }
}
