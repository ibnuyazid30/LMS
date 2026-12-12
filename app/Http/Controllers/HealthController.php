<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Infra\Db;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class HealthController
{
    public function __construct(private Db $db, private \Redis $redis)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->db->value('SELECT 1');
        $this->redis->ping();
        $response->getBody()->write('ok');
        return $response->withHeader('Content-Type', 'text/plain')->withHeader('Cache-Control', 'no-store');
    }
}
