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
        // Body melebihi post_max_size: PHP mengosongkan $_POST/$_FILES sehingga token CSRF
        // ikut hilang. Laporkan sebagai 413 (file terlalu besar), bukan 419.
        $limit = self::iniBytes((string) ini_get('post_max_size'));
        if ($limit > 0 && (int) $request->getHeaderLine('Content-Length') > $limit) {
            throw new HttpException($request, 'File terlalu besar', 413);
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

    private static function iniBytes(string $v): int
    {
        $v = trim($v);
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
