<?php
declare(strict_types=1);

namespace Tests\Integration\Ops;

use App\Domain\User\PasswordHasher;
use App\Domain\User\UserRepository;
use App\Infra\Audit;
use App\Infra\Config;
use App\Ops\AdminAccount;
use Tests\Support\DbTestCase;

final class AdminAccountTest extends DbTestCase
{
    private function svc(): AdminAccount
    {
        $hasher = new PasswordHasher(Config::fromArray(['ARGON_MEMORY_KIB' => '1024', 'ARGON_TIME' => '1']));
        return new AdminAccount(new UserRepository($this->db, $hasher), new Audit($this->db));
    }

    public function test_creates_admin_with_forced_change(): void
    {
        $password = $this->svc()->create('Kepala.TU', 'Kepala Tata Usaha');
        self::assertGreaterThanOrEqual(14, strlen($password));
        $u = $this->db->one("SELECT * FROM users WHERE username = 'kepala.tu'");
        self::assertSame('admin', $u['role']);
        self::assertTrue($u['is_active']);
        self::assertTrue($u['must_change_password']);
        self::assertTrue(password_verify($password, $u['password_hash']));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_logs WHERE action = 'user.create' AND entity_id = ?", [$u['id']]));
    }

    public function test_existing_username_is_refused_and_untouched(): void
    {
        $this->svc()->create('operator', 'Operator');
        $hash = $this->db->value("SELECT password_hash FROM users WHERE username = 'operator'");
        try {
            $this->svc()->create('operator', 'Orang Lain');
            self::fail('harus ditolak');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('sudah dipakai', $e->getMessage());
        }
        self::assertSame($hash, $this->db->value("SELECT password_hash FROM users WHERE username = 'operator'"));
        self::assertSame('Operator', $this->db->value("SELECT name FROM users WHERE username = 'operator'"));
    }

    public function test_invalid_username_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->svc()->create('a b', 'Nama');
    }
}
