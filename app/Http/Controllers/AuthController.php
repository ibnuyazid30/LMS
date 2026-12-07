<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\User\AuthResult;
use App\Domain\User\AuthService;
use App\Domain\User\PasswordHasher;
use App\Domain\User\UserRepository;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use App\Infra\Db;
use App\Infra\RateLimiter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AuthController extends Controller
{
    private const PASSWORD_CHANGE_MAX = 5;

    public function __construct(
        private View $view,
        private AuthService $auth,
        private SessionStore $session,
        private UserRepository $users,
        private PasswordHasher $hasher,
        private Audit $audit,
        private Db $db,
        private RateLimiter $limiter,
    ) {
    }

    public function showLogin(Request $request, Response $response): Response
    {
        if (is_int($this->session->get('uid'))) {
            return $this->redirect($response, '/');
        }
        return $this->view->render($response, 'auth/login.twig');
    }

    public function login(Request $request, Response $response): Response
    {
        $in = $this->input($request);
        $username = $this->str($in, 'username');
        $password = is_string($in['password'] ?? null) ? $in['password'] : '';
        $ip = (string) $request->getAttribute('ip', '0.0.0.0');

        $result = $this->auth->attempt($username, $password, $ip);
        if ($result === AuthResult::Ok) {
            $user = $this->auth->user();
            $this->session->regenerate();
            $this->session->set('uid', (int) $user['id']);
            $this->session->set('epoch', (int) $user['session_epoch']);
            $this->session->set('_csrf', bin2hex(random_bytes(32)));
            return $this->redirect($response, '/');
        }
        [$status, $error] = match ($result) {
            AuthResult::Throttled => [429, sprintf(
                'Terlalu banyak percobaan masuk. Coba lagi dalam %d menit.',
                max(1, (int) ceil($this->auth->throttleSeconds($username, $ip) / 60))
            )],
            AuthResult::Inactive => [403, 'Akun Anda dinonaktifkan. Hubungi admin sekolah.'],
            default => [422, 'Username atau password salah.'],
        };
        return $this->view->render($response, 'auth/login.twig', ['error' => $error, 'username' => $username], $status);
    }

    public function logout(Request $request, Response $response): Response
    {
        $this->session->destroy();
        return $this->redirect($response, '/login');
    }

    public function showChangePassword(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'auth/change_password.twig');
    }

    public function changePassword(Request $request, Response $response): Response
    {
        $user = $this->user($request);
        $in = $this->input($request);
        $current = (string) ($in['current'] ?? '');
        $new = (string) ($in['password'] ?? '');
        $confirm = (string) ($in['password_confirm'] ?? '');
        $hash = (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);
        $limitKey = 'pwchange:u:' . (int) $user['id'];
        if ($this->limiter->tooMany($limitKey, self::PASSWORD_CHANGE_MAX)) {
            $minutes = max(1, (int) ceil($this->limiter->availableIn($limitKey) / 60));
            return $this->view->render($response, 'auth/change_password.twig', ['errors' => [
                'current' => sprintf('Terlalu banyak percobaan. Coba lagi dalam %d menit.', $minutes),
            ]], 429);
        }

        $errors = [];
        if (!$this->hasher->verify($current, $hash)) {
            $this->limiter->hit($limitKey, AuthService::WINDOW);
            $errors['current'] = 'Password saat ini salah.';
        }
        if (mb_strlen($new) < 8) {
            $errors['password'] = 'Password baru minimal 8 karakter.';
        } elseif ($new !== $confirm) {
            $errors['password_confirm'] = 'Konfirmasi password tidak sama.';
        } elseif ($new === $current) {
            $errors['password'] = 'Password baru harus berbeda dari password saat ini.';
        }
        if ($errors) {
            return $this->view->render($response, 'auth/change_password.twig', ['errors' => $errors], 422);
        }
        $epoch = $this->users->setPassword((int) $user['id'], $new, false);
        $this->limiter->clear($limitKey);
        $this->audit->log((int) $user['id'], 'user.password_change', 'user', (int) $user['id']);
        $this->session->regenerate();
        $this->session->set('epoch', $epoch);
        $this->session->flash('success', 'Password berhasil diganti.');
        return $this->redirect($response, '/');
    }
}
