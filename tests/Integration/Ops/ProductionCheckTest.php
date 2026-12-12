<?php
declare(strict_types=1);

namespace Tests\Integration\Ops;

use App\Infra\Config;
use App\Ops\ProductionCheck;
use Tests\Support\DbTestCase;

final class ProductionCheckTest extends DbTestCase
{
    private const GOOD = [
        'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://lms.sekolah.sch.id',
        'APP_KEY' => 'q8Zt4mR2vN7xK1pL9sW3eY6uB0cH5jF8gD2aQ7wE4rT1yU6i', 'SESSION_SECURE_COOKIE' => 'true',
    ];

    public function user(string $username, string $role, string $password, bool $active = true): void
    {
        $this->db->insert('users', ['username' => $username, 'name' => $username, 'role' => $role, 'is_active' => $active,
            'password_hash' => password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1])]);
    }

    /** @return array<string,bool> item => ok */
    private function check(array $over = []): array
    {
        $out = [];
        foreach ((new ProductionCheck(Config::fromArray(array_merge(self::GOOD, $over)), $this->db))->run() as $r) {
            self::assertIsString($r['hint']);
            $out[$r['item']] = $r['ok'];
        }
        return $out;
    }

    public function test_good_production_config_passes(): void
    {
        $this->user('kepsek', 'admin', 'sandi-kuat-sekali');
        $this->user('guru1', 'teacher', 'sandi-guru-yang-lain');
        $result = $this->check();
        self::assertSame(array_keys(array_filter($result, fn ($ok) => !$ok)), [], 'tidak ada positif palsu');
        self::assertCount(7, $result);
    }

    /** @return iterable<string,array{0:array<string,string>,1:?callable,2:string}> */
    public static function bad(): iterable
    {
        yield 'env lokal' => [['APP_ENV' => 'local'], null, 'APP_ENV'];
        yield 'debug' => [['APP_DEBUG' => 'true'], null, 'APP_DEBUG'];
        yield 'key contoh' => [['APP_KEY' => 'ganti-dengan-kunci-acak-panjang'], null, 'APP_KEY'];
        yield 'key pendek' => [['APP_KEY' => 'pendek123'], null, 'APP_KEY'];
        yield 'cookie' => [['SESSION_SECURE_COOKIE' => 'false'], null, 'SESSION_SECURE_COOKIE'];
        yield 'http' => [['APP_URL' => 'http://lms.sekolah.sch.id'], null, 'APP_URL'];
        yield 'admin demo' => [[], fn (self $t) => $t->user('admin', 'admin', 'admin12345'), 'Akun demo'];
        yield 'guru demo' => [[], fn (self $t) => $t->user('guru3', 'teacher', 'guru12345'), 'Akun demo'];
        yield 'siswa demo' => [[], fn (self $t) => $t->user('siswa0001', 'student', 'siswa123'), 'Akun demo'];
        yield 'tanpa admin aktif' => [[], fn (self $t) => $t->user('kepsek2', 'admin', 'sandi-kuat-sekali', false), 'Admin aktif'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bad')]
    public function test_flags_each_bad_setting(array $over, ?callable $setup, string $item): void
    {
        if ($item !== 'Admin aktif') {
            $this->user('kepsek', 'admin', 'sandi-kuat-sekali');
        }
        if ($setup) {
            $setup($this);
        }
        $result = $this->check($over);
        self::assertArrayHasKey($item, $result);
        self::assertFalse($result[$item]);
        self::assertSame([$item], array_keys(array_filter($result, fn ($ok) => !$ok)), 'hanya butir itu yang gagal');
    }
}
