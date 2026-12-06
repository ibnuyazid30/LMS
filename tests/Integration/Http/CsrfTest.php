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

    public function test_get_page_exposes_token_in_meta_tag(): void
    {
        $r = $this->get('/login');
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('<meta name="csrf-token" content="' . $this->session->get('_csrf') . '"', $this->body($r));
    }
}
