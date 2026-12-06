<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Http\ClientIp;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ClientIpTest extends TestCase
{
    public function test_uses_remote_addr_when_no_trusted_proxy(): void
    {
        $r = (new ServerRequestFactory())->createServerRequest('GET', '/', ['REMOTE_ADDR' => '1.2.3.4'])
            ->withHeader('X-Forwarded-For', '9.9.9.9');
        self::assertSame('1.2.3.4', ClientIp::resolve($r, []));
    }

    public function test_uses_forwarded_for_from_trusted_proxy(): void
    {
        $r = (new ServerRequestFactory())->createServerRequest('GET', '/', ['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeader('X-Forwarded-For', '6.6.6.6, 203.0.113.7');
        self::assertSame('203.0.113.7', ClientIp::resolve($r, ['10.0.0.0/8']));
    }

    public function test_skips_trusted_hops_in_chain(): void
    {
        $r = (new ServerRequestFactory())->createServerRequest('GET', '/', ['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeader('X-Forwarded-For', '203.0.113.7, 10.0.0.9');
        self::assertSame('203.0.113.7', ClientIp::resolve($r, ['10.0.0.0/8']));
    }
}
