<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Header keamanan untuk halaman LMS. Respons yang sudah punya CSP sendiri
 * (mis. konten HTML ber-sandbox di /konten/) tidak ditimpa.
 */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    // style-src mengizinkan 'unsafe-inline' karena teks soal Moodle banyak memakai atribut style;
    // HTML soal tetap disanitasi. Skrip hanya dari origin sendiri (tanpa inline/eval).
    public const CSP = "default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; "
        . "style-src 'self' 'unsafe-inline'; script-src 'self'; frame-src 'self'; connect-src 'self'; "
        . "font-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        if (!$response->hasHeader('Content-Security-Policy')) {
            $response = $response
                ->withHeader('Content-Security-Policy', self::CSP)
                ->withHeader('X-Frame-Options', 'SAMEORIGIN');
        }
        $response = $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if (!$response->hasHeader('Cache-Control')) {
            $response = $response->withHeader('Cache-Control', 'no-store, private');
        }
        return $response;
    }
}
