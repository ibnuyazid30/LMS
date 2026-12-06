<?php
declare(strict_types=1);

namespace App\Domain\User;

use App\Infra\Config;

/** Hash password dengan argon2id. Parameter dikalibrasi lewat .env (lihat docs/tuning.md). */
final class PasswordHasher
{
    /** @var array{memory_cost:int,time_cost:int,threads:int} */
    private array $options;
    private ?string $dummy = null;

    public function __construct(Config $config)
    {
        $this->options = [
            'memory_cost' => $config->int('ARGON_MEMORY_KIB', 19456),
            'time_cost' => $config->int('ARGON_TIME', 2),
            'threads' => 1,
        ];
    }

    public function hash(string $plain): string
    {
        return password_hash($plain, PASSWORD_ARGON2ID, $this->options);
    }

    public function verify(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, $this->options);
    }

    /** Verifikasi palsu agar waktu respons sama saat username tidak ada (cegah enumerasi). */
    public function burn(string $plain): void
    {
        $this->dummy ??= $this->hash('dummy-password');
        password_verify($plain, $this->dummy);
    }
}
