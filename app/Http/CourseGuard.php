<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\Course\CourseAccess;
use App\Domain\Course\CourseRepository;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * Memuat kelas dari URL dan memastikan pengguna berhak. Dipakai setiap controller
 * yang berada di bawah /kelas/{id}.
 */
final class CourseGuard
{
    public function __construct(private CourseRepository $courses, private CourseAccess $access)
    {
    }

    /** @return array{0:array<string,mixed>,1:string} [kelas, peran] */
    public function view(ServerRequestInterface $request, int $courseId): array
    {
        $course = $this->courses->find($courseId);
        if ($course === null) {
            throw new HttpNotFoundException($request);
        }
        $role = $this->access->roleIn((array) $request->getAttribute('user'), $courseId);
        if ($role === null) {
            throw new HttpForbiddenException($request);
        }
        return [$course, $role];
    }

    /** @return array<string,mixed> kelas */
    public function manage(ServerRequestInterface $request, int $courseId): array
    {
        [$course, $role] = $this->view($request, $courseId);
        if (!in_array($role, ['admin', 'teacher'], true)) {
            throw new HttpForbiddenException($request);
        }
        return $course;
    }
}
