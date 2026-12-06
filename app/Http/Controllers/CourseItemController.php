<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Course\CourseItemRepository;
use App\Http\CourseGuard;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CourseItemController extends Controller
{
    public function __construct(private CourseGuard $guard, private CourseItemRepository $items)
    {
    }

    /** POST ids[] + parent (id topik tujuan). */
    public function reorder(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $in = $this->input($request);
        $ids = is_array($in['ids'] ?? null) ? array_map('intval', $in['ids']) : [];
        try {
            $this->items->reorder((int) $course['id'], (int) ($in['parent'] ?? 0), $ids);
        } catch (\DomainException $e) {
            return $this->json($response, ['error' => $e->getMessage()], 422);
        }
        return $response->withStatus(204);
    }
}
