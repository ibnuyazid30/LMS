<?php
declare(strict_types=1);

namespace Tests\Integration\Admin;

use Tests\Support\HttpTestCase;

final class UserAdminTest extends HttpTestCase
{
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('admin', ['username' => 'admin1']);
        $this->actingAs($this->admin);
    }

    public function test_student_and_teacher_get_403(): void
    {
        $this->actingAs($this->createUser('student'));
        self::assertSame(403, $this->get('/admin/pengguna')->getStatusCode());
        $this->actingAs($this->createUser('teacher'));
        self::assertSame(403, $this->get('/admin/pengguna')->getStatusCode());
        self::assertSame(403, $this->post('/admin/pengguna/baru', ['username' => 'x'])->getStatusCode());
    }

    public function test_index_lists_and_filters_users(): void
    {
        $this->createUser('student', ['username' => 'siti', 'name' => 'Siti Aminah']);
        $this->createUser('teacher', ['username' => 'pakbudi', 'name' => 'Budi Guru']);
        $body = $this->body($this->get('/admin/pengguna?q=aminah'));
        self::assertStringContainsString('Siti Aminah', $body);
        self::assertStringNotContainsString('Budi Guru', $body);
        $body = $this->body($this->get('/admin/pengguna?role=teacher'));
        self::assertStringContainsString('Budi Guru', $body);
        self::assertStringNotContainsString('Siti Aminah', $body);
    }

    public function test_create_user(): void
    {
        $r = $this->post('/admin/pengguna/baru', [
            'username' => 'Siswa.Baru', 'name' => 'Siswa Baru', 'email' => '', 'password' => 'awal12345', 'role' => 'student',
        ]);
        self::assertSame(302, $r->getStatusCode());
        $row = $this->db->one("SELECT * FROM users WHERE username = 'siswa.baru'");
        self::assertNotNull($row);
        self::assertTrue($row['must_change_password']);
        self::assertTrue(password_verify('awal12345', $row['password_hash']));
        self::assertNull($row['email']);
    }

    public function test_create_duplicate_username_fails(): void
    {
        $this->createUser('student', ['username' => 'kembar']);
        $r = $this->post('/admin/pengguna/baru', [
            'username' => 'KEMBAR', 'name' => 'X', 'password' => 'awal12345', 'role' => 'student',
        ]);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('Username sudah dipakai', $this->body($r));
    }

    public function test_update_user_fields(): void
    {
        $u = $this->createUser('student', ['username' => 'lama']);
        $r = $this->post("/admin/pengguna/{$u['id']}", [
            'username' => 'baru', 'name' => 'Nama Baru', 'email' => 'a@b.id', 'role' => 'teacher', 'is_active' => '1',
        ]);
        self::assertSame(302, $r->getStatusCode());
        $row = $this->db->one('SELECT username, name, email, role FROM users WHERE id = ?', [$u['id']]);
        self::assertSame(['username' => 'baru', 'name' => 'Nama Baru', 'email' => 'a@b.id', 'role' => 'teacher'], $row);
    }

    public function test_deactivate_user_by_omitting_checkbox(): void
    {
        $u = $this->createUser('student');
        $this->post("/admin/pengguna/{$u['id']}", ['username' => $u['username'], 'name' => $u['name'], 'role' => 'student']);
        self::assertFalse($this->db->value('SELECT is_active FROM users WHERE id = ?', [$u['id']]));
    }

    public function test_admin_cannot_deactivate_or_demote_self(): void
    {
        $r = $this->post("/admin/pengguna/{$this->admin['id']}", [
            'username' => 'admin1', 'name' => 'Admin', 'role' => 'teacher',
        ]);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('tidak dapat menonaktifkan atau menurunkan peran akun sendiri', $this->body($r));
        self::assertSame('admin', $this->db->value('SELECT role FROM users WHERE id = ?', [$this->admin['id']]));
    }

    public function test_reset_password_changes_hash_and_audits(): void
    {
        $u = $this->createUser('student');
        $r = $this->post("/admin/pengguna/{$u['id']}/reset-password", ['password' => 'reset12345']);
        self::assertSame(302, $r->getStatusCode());
        $row = $this->db->one('SELECT password_hash, must_change_password FROM users WHERE id = ?', [$u['id']]);
        self::assertTrue(password_verify('reset12345', $row['password_hash']));
        self::assertTrue($row['must_change_password']);
        $audit = $this->db->one("SELECT user_id, ip FROM audit_logs WHERE action = 'user.password_reset' AND entity_id = ?", [$u['id']]);
        self::assertSame((int) $this->admin['id'], $audit['user_id']);
        self::assertSame('10.0.0.1', $audit['ip']);
    }

    public function test_reset_password_without_value_generates_one_and_shows_it_once(): void
    {
        $u = $this->createUser('student');
        $this->post("/admin/pengguna/{$u['id']}/reset-password", ['password' => '']);
        $flash = $this->session->get('_flash')[0]['message'] ?? '';
        self::assertMatchesRegularExpression('/Password baru: ([A-Za-z0-9]{10})/', $flash);
        preg_match('/Password baru: ([A-Za-z0-9]{10})/', $flash, $m);
        self::assertTrue(password_verify($m[1], (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$u['id']])));
    }

    public function test_edit_unknown_user_404(): void
    {
        self::assertSame(404, $this->get('/admin/pengguna/999999')->getStatusCode());
    }
}
