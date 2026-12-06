<?php
declare(strict_types=1);

namespace App\Domain\User;

use App\Infra\Config;
use App\Infra\RateLimiter;

final class AuthService
{
    public const DEFAULT_MAX_PER_USERNAME = 5;
    // Tinggi karena seluruh siswa sering keluar lewat SATU IP publik (NAT Wi-Fi sekolah).
    // Perlindungan utama terhadap tebak password adalah batas per username.
    public const DEFAULT_MAX_PER_IP = 300;
    public const WINDOW = 300;

    private int $maxPerUsername;
    private int $maxPerIp;

    /** @var array<string,mixed>|null */
    private ?array $user = null;

    public function __construct(
        private UserRepository $users,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        Config $config,
    ) {
        $this->maxPerUsername = $config->int('LOGIN_MAX_PER_USERNAME', self::DEFAULT_MAX_PER_USERNAME);
        $this->maxPerIp = $config->int('LOGIN_MAX_PER_IP', self::DEFAULT_MAX_PER_IP);
    }

    public function attempt(string $username, string $password, string $ip): AuthResult
    {
        $this->user = null;
        $username = UserRepository::normalizeUsername($username);
        $uKey = 'login:u:' . sha1($username);
        $ipKey = 'login:ip:' . $ip;
        if ($this->limiter->tooMany($uKey, $this->maxPerUsername) || $this->limiter->tooMany($ipKey, $this->maxPerIp)) {
            return AuthResult::Throttled;
        }
        $row = $username === '' ? null : $this->users->findByUsername($username);
        if ($row === null) {
            $this->hasher->burn($password);
        }
        if ($row === null || !$this->hasher->verify($password, (string) $row['password_hash'])) {
            $this->limiter->hit($uKey, self::WINDOW);
            $this->limiter->hit($ipKey, self::WINDOW);
            return AuthResult::Invalid;
        }
        if (!$row['is_active']) {
            return AuthResult::Inactive;
        }
        $this->limiter->clear($uKey);
        if ($this->hasher->needsRehash((string) $row['password_hash'])) {
            $this->users->setPassword((int) $row['id'], $password, (bool) $row['must_change_password']);
        }
        $this->users->touchLogin((int) $row['id']);
        unset($row['password_hash']);
        $this->user = $row;
        return AuthResult::Ok;
    }

    /** @return array<string,mixed>|null pengguna dari attempt() terakhir yang berhasil */
    public function user(): ?array
    {
        return $this->user;
    }

    public function throttleSeconds(string $username, string $ip): int
    {
        return max(
            $this->limiter->availableIn('login:u:' . sha1(UserRepository::normalizeUsername($username))),
            $this->limiter->availableIn('login:ip:' . $ip)
        );
    }
}
