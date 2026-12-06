<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Session\SessionStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpException;

/**
 * Semua request yang mengubah data (POST/PUT/PATCH/DELETE) wajib membawa token CSRF
 * di field `_csrf` atau header `X-CSRF-Token` (dipakai htmx & fetch).
 */
final class CsrfMiddleware implements MiddlewareInterface
{
    public function __construct(private SessionStore $session)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true) || $request->getAttribute('stateless')) {
            return $handler->handle($request);
        }
        $expected = $this->session->get('_csrf');
        $body = $request->getParsedBody();
        $given = is_array($body) && isset($body['_csrf']) && is_string($body['_csrf'])
            ? $body['_csrf']
            : $request->getHeaderLine('X-CSRF-Token');
        if (!is_string($expected) || $expected === '' || $given === '' || !hash_equals($expected, $given)) {
            throw new HttpException($request, 'Token CSRF tidak valid', 419);
        }
        return $handler->handle($request);
    }
}
