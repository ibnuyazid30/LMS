<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DashboardController extends Controller
{
    public function __construct(private View $view)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'dashboard.twig');
    }
}
