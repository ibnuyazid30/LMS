<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Course\CourseRepository;
use App\Http\View;
use App\Infra\Db;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DashboardController extends Controller
{
    public function __construct(private View $view, private CourseRepository $courses, private Db $db)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $user = $this->user($request);
        $data = ['courses' => $this->courses->forUser((int) $user['id'])];
        if ($user['role'] === 'admin') {
            $data['stats'] = $this->db->one(
                "SELECT (SELECT count(*) FROM users WHERE role = 'student') AS students,
                        (SELECT count(*) FROM users WHERE role = 'teacher') AS teachers,
                        (SELECT count(*) FROM courses) AS courses,
                        (SELECT count(*) FROM cohorts) AS cohorts"
            );
        }
        return $this->view->render($response, 'dashboard.twig', $data);
    }
}
