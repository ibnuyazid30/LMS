<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\ClientIp;
use App\Infra\Audit;
use App\Infra\Config;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Menaruh IP klien di atribut request `ip` dan di log audit. */
final class ClientIpMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $trusted;

    public function __construct(Config $config, private Audit $audit)
    {
        $this->trusted = array_values(array_filter(array_map('trim', explode(',', (string) $config->get('TRUSTED_PROXIES', '')))));
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $ip = ClientIp::resolve($request, $this->trusted);
        $this->audit->setIp($ip);
        return $handler->handle($request->withAttribute('ip', $ip));
    }
}
