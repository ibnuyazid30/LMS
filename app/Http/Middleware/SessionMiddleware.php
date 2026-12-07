<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Session\SessionStore;
use App\Http\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Memulai session (kecuali untuk path tanpa session), menyiapkan token CSRF,
 * dan membagikan token + flash message ke template.
 */
final class SessionMiddleware implements MiddlewareInterface
{
    /** Prefix path yang tidak butuh session (hemat akses Redis). */
    private const STATELESS = ['/health', '/konten/', '/assets/'];

    public function __construct(private SessionStore $session, private View $view)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        foreach (self::STATELESS as $prefix) {
            if ($path === rtrim($prefix, '/') || str_starts_with($path, $prefix)) {
                return $handler->handle($request->withAttribute('stateless', true));
            }
        }
        $this->session->start();
        $token = $this->session->get('_csrf');
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('_csrf', $token);
        }
        $this->view->share('csrf', \App\Http\Csrf::mask($token));
        $this->view->share('flashes', $this->session->takeFlashes());
        return $handler->handle($request);
    }
}
