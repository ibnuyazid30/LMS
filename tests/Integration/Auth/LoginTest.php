<?php
declare(strict_types=1);

namespace Tests\Integration\Auth;

use Tests\Support\HttpTestCase;

final class LoginTest extends HttpTestCase
{
    public function test_valid_login_redirects_home_and_regenerates_session(): void
    {
        $u = $this->createUser('student', ['username' => 'budi']);
        $r = $this->post('/login', ['username' => 'budi', 'password' => 'rahasia123']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('/', $r->getHeaderLine('Location'));
        self::assertSame((int) $u['id'], $this->session->get('uid'));
        self::assertSame(1, $this->session->regenerated);
        self::assertNotNull($this->db->value('SELECT last_login_at FROM users WHERE id = ?', [$u['id']]));
    }

    public function test_username_is_trimmed_and_lowercased(): void
    {
        $this->createUser('student', ['username' => 'budi']);
        $r = $this->post('/login', ['username' => '  Budi ', 'password' => 'rahasia123']);
        self::assertSame(302, $r->getStatusCode());
    }

    public function test_wrong_password_shows_generic_error(): void
    {
        $this->createUser('student', ['username' => 'budi']);
        $r = $this->post('/login', ['username' => 'budi', 'password' => 'salah']);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('Username atau password salah', $this->body($r));
        self::assertNull($this->session->get('uid'));
    }

    public function test_unknown_user_shows_same_generic_error(): void
    {
        $r = $this->post('/login', ['username' => 'tidakada', 'password' => 'salah']);
        self::assertStringContainsString('Username atau password salah', $this->body($r));
    }

    public function test_sixth_attempt_for_same_username_is_throttled_even_with_correct_password(): void
    {
        $this->createUser('student', ['username' => 'budi']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['username' => 'budi', 'password' => 'salah'], ['X-Test-Ip' => "10.0.1.$i"]);
        }
        $r = $this->post('/login', ['username' => 'budi', 'password' => 'rahasia123'], ['X-Test-Ip' => '10.0.2.1']);
        self::assertSame(429, $r->getStatusCode());
        self::assertStringContainsString('Terlalu banyak percobaan', $this->body($r));
        self::assertNull($this->session->get('uid'));
    }

    public function test_school_nat_ip_is_not_locked_out_by_a_few_dozen_typos(): void
    {
        // Seluruh siswa biasanya keluar lewat satu IP publik (NAT Wi-Fi sekolah).
        $this->createUser('student', ['username' => 'ani']);
        for ($i = 0; $i < 60; $i++) {
            $this->post('/login', ['username' => "user$i", 'password' => 'salah'], ['X-Test-Ip' => '10.9.9.9']);
        }
        $r = $this->post('/login', ['username' => 'ani', 'password' => 'rahasia123'], ['X-Test-Ip' => '10.9.9.9']);
        self::assertSame(302, $r->getStatusCode());
    }

    public function test_ip_is_throttled_after_configured_ip_limit(): void
    {
        $this->createUser('student', ['username' => 'ani']);
        $limiter = $this->app->getContainer()->get(\App\Infra\RateLimiter::class);
        for ($i = 0; $i < \App\Domain\User\AuthService::DEFAULT_MAX_PER_IP; $i++) {
            $limiter->hit('login:ip:10.9.9.9', 300);
        }
        $r = $this->post('/login', ['username' => 'ani', 'password' => 'rahasia123'], ['X-Test-Ip' => '10.9.9.9']);
        self::assertSame(429, $r->getStatusCode());
    }

    public function test_successful_login_clears_username_counter(): void
    {
        $this->createUser('student', ['username' => 'budi']);
        for ($i = 0; $i < 4; $i++) {
            $this->post('/login', ['username' => 'budi', 'password' => 'salah']);
        }
        $this->post('/login', ['username' => 'budi', 'password' => 'rahasia123']);
        $this->session->remove('uid');
        for ($i = 0; $i < 4; $i++) {
            $this->post('/login', ['username' => 'budi', 'password' => 'salah']);
        }
        $r = $this->post('/login', ['username' => 'budi', 'password' => 'rahasia123']);
        self::assertSame(302, $r->getStatusCode());
    }

    public function test_inactive_user_cannot_login(): void
    {
        $this->createUser('student', ['username' => 'budi', 'is_active' => false]);
        $r = $this->post('/login', ['username' => 'budi', 'password' => 'rahasia123']);
        self::assertSame(403, $r->getStatusCode());
        self::assertStringContainsString('Akun Anda dinonaktifkan', $this->body($r));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $r = $this->get('/');
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('/login', $r->getHeaderLine('Location'));
    }

    public function test_htmx_guest_gets_hx_redirect(): void
    {
        $r = $this->get('/', ['HX-Request' => 'true']);
        self::assertSame('/login', $r->getHeaderLine('HX-Redirect'));
    }

    public function test_deactivated_user_with_session_is_logged_out(): void
    {
        $u = $this->createUser('student', ['is_active' => false]);
        $this->actingAs($u);
        $r = $this->get('/');
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('/login', $r->getHeaderLine('Location'));
    }

    public function test_must_change_password_forces_redirect(): void
    {
        $u = $this->createUser('student', ['must_change_password' => true]);
        $this->actingAs($u);
        $r = $this->get('/');
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('/akun/password', $r->getHeaderLine('Location'));
        self::assertSame(200, $this->get('/akun/password')->getStatusCode());
    }

    public function test_change_password_clears_flag_and_writes_audit(): void
    {
        $u = $this->createUser('student', ['must_change_password' => true]);
        $this->actingAs($u);
        $r = $this->post('/akun/password', ['current' => 'rahasia123', 'password' => 'baru12345', 'password_confirm' => 'baru12345']);
        self::assertSame(302, $r->getStatusCode());
        $row = $this->db->one('SELECT password_hash, must_change_password FROM users WHERE id = ?', [$u['id']]);
        self::assertFalse($row['must_change_password']);
        self::assertTrue(password_verify('baru12345', $row['password_hash']));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_logs WHERE action = 'user.password_change' AND entity_id = ?", [$u['id']]));
    }

    public function test_change_password_rejects_short_or_mismatched(): void
    {
        $u = $this->createUser('student');
        $this->actingAs($u);
        $r = $this->post('/akun/password', ['current' => 'rahasia123', 'password' => 'pendek', 'password_confirm' => 'pendek']);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('minimal 8 karakter', $this->body($r));
        $r = $this->post('/akun/password', ['current' => 'rahasia123', 'password' => 'panjang123', 'password_confirm' => 'beda12345']);
        self::assertStringContainsString('tidak sama', $this->body($r));
        $r = $this->post('/akun/password', ['current' => 'keliru', 'password' => 'panjang123', 'password_confirm' => 'panjang123']);
        self::assertStringContainsString('Password saat ini salah', $this->body($r));
    }

    public function test_logout_destroys_session(): void
    {
        $u = $this->createUser('student');
        $this->actingAs($u);
        $r = $this->post('/logout');
        self::assertSame(302, $r->getStatusCode());
        self::assertNull($this->session->get('uid'));
    }

    public function test_logged_in_user_visiting_login_is_redirected_home(): void
    {
        $this->actingAs($this->createUser('teacher'));
        self::assertSame('/', $this->get('/login')->getHeaderLine('Location'));
    }
}
