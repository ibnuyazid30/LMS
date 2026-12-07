<?php
declare(strict_types=1);

namespace App\Ops;

use App\Infra\Config;
use App\Infra\Db;

/** Daftar periksa konfigurasi produksi (`bin/console security:check`). */
final class ProductionCheck
{
    /** Akun yang dibuat `bin/console seed` beserta sandi bawaannya. */
    private const DEMO_ACCOUNTS = [
        'admin' => 'admin12345', 'guru1' => 'guru12345', 'guru2' => 'guru12345', 'guru3' => 'guru12345',
        'guru4' => 'guru12345', 'guru5' => 'guru12345', 'siswa0001' => 'siswa123',
    ];
    private const EXAMPLE_KEY = 'ganti-dengan-kunci-acak-panjang';

    public function __construct(private Config $config, private Db $db)
    {
    }

    /** @return list<array{ok:bool, item:string, hint:string}> */
    public function run(): array
    {
        $key = (string) $this->config->get('APP_KEY', '');
        $demo = $this->demoAccounts();
        return [
            self::row($this->config->get('APP_ENV') === 'production', 'APP_ENV', 'Isi APP_ENV=production di .env.'),
            self::row(!$this->config->bool('APP_DEBUG', false), 'APP_DEBUG', 'Isi APP_DEBUG=false: mode debug menampilkan detail error ke pengguna.'),
            self::row(strlen($key) >= 32 && $key !== self::EXAMPLE_KEY, 'APP_KEY',
                'Isi APP_KEY dengan kunci acak ≥ 32 karakter, mis. hasil `openssl rand -base64 48`.'),
            self::row($this->config->bool('SESSION_SECURE_COOKIE', false), 'SESSION_SECURE_COOKIE',
                'Isi SESSION_SECURE_COOKIE=true agar cookie sesi hanya dikirim lewat HTTPS.'),
            self::row(str_starts_with((string) $this->config->get('APP_URL', ''), 'https://'), 'APP_URL', 'APP_URL harus memakai https://.'),
            self::row($demo === [], 'Akun demo', $demo === []
                ? 'Tidak ada akun contoh dengan sandi bawaan.'
                : 'Akun contoh dengan sandi bawaan masih aktif: ' . implode(', ', $demo) . '. Nonaktifkan atau reset sandinya.'),
            self::row((int) $this->db->value("SELECT count(*) FROM users WHERE role = 'admin' AND is_active") > 0, 'Admin aktif',
                'Belum ada admin aktif. Buat dengan `bin/console admin:create --username=... --nama="..."`.'),
        ];
    }

    /** @return list<string> username akun contoh aktif yang sandinya masih bawaan */
    private function demoAccounts(): array
    {
        $found = [];
        $rows = $this->db->all('SELECT username, password_hash FROM users WHERE is_active AND username IN ('
            . implode(',', array_fill(0, count(self::DEMO_ACCOUNTS), '?')) . ')', array_keys(self::DEMO_ACCOUNTS));
        foreach ($rows as $r) {
            if (password_verify(self::DEMO_ACCOUNTS[$r['username']], (string) $r['password_hash'])) {
                $found[] = (string) $r['username'];
            }
        }
        sort($found);
        return $found;
    }

    /** @return array{ok:bool, item:string, hint:string} */
    private static function row(bool $ok, string $item, string $hint): array
    {
        return ['ok' => $ok, 'item' => $item, 'hint' => $hint];
    }
}
