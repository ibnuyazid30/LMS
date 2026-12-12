<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;

/** Membatasi route untuk peran tertentu. Dipasang setelah AuthMiddleware. */
final class RoleMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $roles;

    public function __construct(string ...$roles)
    {
        $this->roles = array_values($roles);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if (!is_array($user) || !in_array($user['role'], $this->roles, true)) {
            throw new HttpForbiddenException($request);
        }
        return $handler->handle($request);
    }
}
