<?php
declare(strict_types=1);

namespace Tests\Integration\Http;

use Tests\Support\HttpTestCase;

final class HealthTest extends HttpTestCase
{
    public function test_health_returns_ok_when_db_and_redis_reachable(): void
    {
        $r = $this->get('/health');
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('ok', $this->body($r));
    }

    public function test_unknown_route_returns_404_page(): void
    {
        $r = $this->get('/tidak-ada');
        self::assertSame(404, $r->getStatusCode());
        self::assertStringContainsString('Halaman tidak ditemukan', $this->body($r));
    }
}
