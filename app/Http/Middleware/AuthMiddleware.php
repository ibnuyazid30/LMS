<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\User\UserRepository;
use App\Http\Session\SessionStore;
use App\Http\View;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Wajib login. Pengguna dimuat ulang dari DB (lookup primary key) setiap request sehingga
 * akun yang dinonaktifkan langsung keluar. Atribut request `user` berisi baris pengguna.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    private const PASSWORD_PATHS = ['/akun/password', '/logout'];

    public function __construct(
        private SessionStore $session,
        private UserRepository $users,
        private View $view,
        private ResponseFactoryInterface $responses,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uid = $this->session->get('uid');
        $user = is_int($uid) ? $this->users->find($uid) : null;
        // Sandi diganti/direset sejak sesi ini dibuat → sesi berakhir.
        $stale = $user !== null && (int) ($this->session->get('epoch') ?? 0) !== (int) $user['session_epoch'];
        if ($user === null || !$user['is_active'] || $stale) {
            if ($user !== null) {
                $this->session->destroy();
            }
            return $this->unauthenticated($request);
        }
        if ($user['must_change_password'] && !in_array($request->getUri()->getPath(), self::PASSWORD_PATHS, true)) {
            return $this->redirect($request, '/akun/password');
        }
        $this->view->share('user', $user);
        return $handler->handle($request->withAttribute('user', $user));
    }

    private function unauthenticated(ServerRequestInterface $request): ResponseInterface
    {
        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            $r = $this->responses->createResponse(401);
            $r->getBody()->write('{"error":"Sesi berakhir, silakan masuk lagi."}');
            return $r->withHeader('Content-Type', 'application/json');
        }
        return $this->redirect($request, '/login');
    }

    private function redirect(ServerRequestInterface $request, string $to): ResponseInterface
    {
        if ($request->hasHeader('HX-Request')) {
            return $this->responses->createResponse(200)->withHeader('HX-Redirect', $to);
        }
        return $this->responses->createResponse(302)->withHeader('Location', $to);
    }
}
