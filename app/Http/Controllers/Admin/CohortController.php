<?php
declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Course\CohortRepository;
use App\Domain\Course\CourseRepository;
use App\Domain\Course\EnrolmentService;
use App\Domain\User\UserRepository;
use App\Http\Controllers\Controller;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CohortController extends Controller
{
    public function __construct(
        private View $view,
        private CohortRepository $cohorts,
        private UserRepository $users,
        private EnrolmentService $enrolment,
        private SessionStore $session,
        private Audit $audit,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/cohorts/index.twig', ['items' => $this->cohorts->all()]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/cohorts/form.twig', ['item' => []]);
    }

    public function store(Request $request, Response $response): Response
    {
        $in = array_map(fn ($v) => is_string($v) ? trim($v) : '', $this->input($request));
        $errors = $this->validate($in, null);
        if ($errors) {
            return $this->view->render($response, 'admin/cohorts/form.twig', ['item' => $in, 'errors' => $errors], 422);
        }
        $id = $this->cohorts->create($in);
        $this->session->flash('success', 'Rombel dibuat. Tambahkan anggotanya.');
        return $this->redirect($response, "/admin/rombel/$id");
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $item = $this->cohorts->find((int) $args['id']);
        $this->notFoundUnless($item, $request);
        return $this->view->render($response, 'admin/cohorts/form.twig', [
            'item' => $item,
            'members' => $this->cohorts->members((int) $item['id']),
            'courses' => $this->cohorts->courses((int) $item['id']),
        ]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $this->notFoundUnless($this->cohorts->find($id), $request);
        $in = array_map(fn ($v) => is_string($v) ? trim($v) : '', $this->input($request));
        $errors = $this->validate($in, $id);
        if ($errors) {
            return $this->view->render($response, 'admin/cohorts/form.twig', ['item' => $in + ['id' => $id], 'errors' => $errors], 422);
        }
        $this->cohorts->update($id, $in);
        $this->session->flash('success', 'Rombel disimpan.');
        return $this->redirect($response, "/admin/rombel/$id");
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $item = $this->cohorts->find((int) $args['id']);
        $this->notFoundUnless($item, $request);
        $this->cohorts->delete((int) $item['id']);
        $this->audit->log((int) $this->user($request)['id'], 'cohort.delete', 'cohort', (int) $item['id'], ['code' => $item['code']]);
        $this->session->flash('success', 'Rombel dihapus.');
        return $this->redirect($response, '/admin/rombel');
    }

    public function addMembers(Request $request, Response $response, array $args): Response
    {
        $cohort = $this->cohorts->find((int) $args['id']);
        $this->notFoundUnless($cohort, $request);
        $lines = preg_split('/[\r\n,;]+/', (string) ($this->input($request)['usernames'] ?? '')) ?: [];
        $added = 0;
        $missing = [];
        foreach (array_unique(array_filter(array_map('trim', $lines))) as $username) {
            $user = $this->users->findByUsername($username);
            if ($user === null || $user['role'] !== 'student') {
                $missing[] = $username;
                continue;
            }
            $this->enrolment->addCohortMember((int) $cohort['id'], (int) $user['id']);
            $added++;
        }
        $this->session->flash('success', "$added siswa ditambahkan ke rombel.");
        if ($missing) {
            $this->session->flash('error', 'Tidak ditemukan / bukan siswa: ' . implode(', ', array_slice($missing, 0, 50)));
        }
        return $this->redirect($response, "/admin/rombel/{$cohort['id']}");
    }

    public function removeMember(Request $request, Response $response, array $args): Response
    {
        $cohort = $this->cohorts->find((int) $args['id']);
        $this->notFoundUnless($cohort, $request);
        $this->enrolment->removeCohortMember((int) $cohort['id'], (int) $args['uid']);
        $this->session->flash('success', 'Anggota dikeluarkan dari rombel.');
        return $this->redirect($response, "/admin/rombel/{$cohort['id']}");
    }

    /** @return array<string,string> */
    private function validate(array $in, ?int $id): array
    {
        $errors = CourseRepository::validate($in);
        if (!isset($errors['code']) && $this->cohorts->codeExists($in['code'], $id)) {
            $errors['code'] = 'Kode rombel sudah dipakai.';
        }
        return $errors;
    }
}
