<?php
declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\User\UserRepository;
use App\Domain\User\UserValidator;
use App\Http\Controllers\Controller;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UserController extends Controller
{
    public function __construct(
        private View $view,
        private UserRepository $users,
        private SessionStore $session,
        private Audit $audit,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $filter = ['q' => trim((string) ($q['q'] ?? '')), 'role' => (string) ($q['role'] ?? '')];
        $result = $this->users->paginate($filter, (int) ($q['page'] ?? 1));
        return $this->view->render($response, 'admin/users/index.twig', ['result' => $result, 'filter' => $filter]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/users/form.twig', ['item' => ['role' => 'student', 'is_active' => true]]);
    }

    public function store(Request $request, Response $response): Response
    {
        $in = $this->input($request);
        $errors = UserValidator::validate($in, true);
        if (!isset($errors['username']) && $this->users->usernameExists($this->str($in, 'username'))) {
            $errors['username'] = 'Username sudah dipakai.';
        }
        if ($errors) {
            return $this->view->render($response, 'admin/users/form.twig', ['item' => $in, 'errors' => $errors], 422);
        }
        $id = $this->users->create([
            'username' => $this->str($in, 'username'),
            'name' => $this->str($in, 'name'),
            'email' => $this->str($in, 'email'),
            'role' => (string) $in['role'],
            'password' => (string) $in['password'],
            'must_change_password' => true,
        ]);
        $this->audit->log((int) $this->user($request)['id'], 'user.create', 'user', $id, ['username' => $this->str($in, 'username')]);
        $this->session->flash('success', 'Pengguna berhasil ditambahkan.');
        return $this->redirect($response, '/admin/pengguna');
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $item = $this->users->find((int) $args['id']);
        $this->notFoundUnless($item, $request);
        return $this->view->render($response, 'admin/users/form.twig', ['item' => $item]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $item = $this->users->find($id);
        $this->notFoundUnless($item, $request);
        $in = $this->input($request);
        $data = [
            'username' => $this->str($in, 'username'),
            'name' => $this->str($in, 'name'),
            'email' => $this->str($in, 'email'),
            'role' => (string) ($in['role'] ?? ''),
            'is_active' => !empty($in['is_active']),
        ];
        $errors = UserValidator::validate($data, false);
        if (!isset($errors['username']) && $this->users->usernameExists($data['username'], $id)) {
            $errors['username'] = 'Username sudah dipakai.';
        }
        $self = $id === (int) $this->user($request)['id'];
        if ($self && (!$data['is_active'] || $data['role'] !== 'admin')) {
            $errors['role'] = 'Anda tidak dapat menonaktifkan atau menurunkan peran akun sendiri.';
        }
        if ($errors) {
            return $this->view->render($response, 'admin/users/form.twig', ['item' => $data + ['id' => $id], 'errors' => $errors], 422);
        }
        $this->users->update($id, $data);
        $changes = array_diff_assoc(array_map('strval', $data), array_map('strval', array_intersect_key($item, $data)));
        $this->audit->log((int) $this->user($request)['id'], 'user.update', 'user', $id, ['changes' => array_keys($changes)]);
        $this->session->flash('success', 'Data pengguna disimpan.');
        return $this->redirect($response, '/admin/pengguna');
    }

    public function resetPassword(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $item = $this->users->find($id);
        $this->notFoundUnless($item, $request);
        $password = (string) ($this->input($request)['password'] ?? '');
        $generated = $password === '';
        if ($generated) {
            $password = UserValidator::randomPassword();
        } elseif (mb_strlen($password) < 8) {
            $this->session->flash('error', 'Password minimal 8 karakter.');
            return $this->redirect($response, "/admin/pengguna/$id");
        }
        $this->users->setPassword($id, $password, true);
        $this->audit->log((int) $this->user($request)['id'], 'user.password_reset', 'user', $id);
        $this->session->flash('success', $generated
            ? sprintf('Password %s direset. Password baru: %s (catat sekarang, tidak ditampilkan lagi)', $item['username'], $password)
            : sprintf('Password %s direset. Pengguna wajib menggantinya saat masuk.', $item['username']));
        return $this->redirect($response, "/admin/pengguna/$id");
    }
}
