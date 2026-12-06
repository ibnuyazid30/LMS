<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Utilitas bersama untuk controller. */
abstract class Controller
{
    protected function redirect(Response $response, string $to, int $status = 302): Response
    {
        return $response->withStatus($status)->withHeader('Location', $to);
    }

    /** @return array<string,mixed> */
    protected function input(Request $request): array
    {
        $body = $request->getParsedBody();
        return is_array($body) ? $body : [];
    }

    protected function str(array $input, string $key, string $default = ''): string
    {
        $v = $input[$key] ?? $default;
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    /** @return array<string,mixed> */
    protected function user(Request $request): array
    {
        return (array) $request->getAttribute('user');
    }

    protected function notFoundUnless(mixed $condition, Request $request): void
    {
        if (!$condition) {
            throw new HttpNotFoundException($request);
        }
    }

    protected function forbidUnless(bool $condition, Request $request): void
    {
        if (!$condition) {
            throw new HttpForbiddenException($request);
        }
    }

    protected function json(Response $response, mixed $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }
}
