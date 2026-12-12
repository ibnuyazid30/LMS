<?php
declare(strict_types=1);

namespace App\Ops;

use App\Domain\User\UserRepository;
use App\Domain\User\UserValidator;
use App\Infra\Audit;

/** Membuat akun admin dari konsol (instalasi baru di produksi, tanpa `seed`). */
final class AdminAccount
{
    public function __construct(private UserRepository $users, private Audit $audit)
    {
    }

    /** @return string sandi sementara (wajib diganti saat masuk pertama) */
    public function create(string $username, string $name): string
    {
        $password = UserValidator::randomPassword(14);
        $errors = UserValidator::validate(['username' => $username, 'name' => $name, 'role' => 'admin', 'password' => $password], true);
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }
        if ($this->users->usernameExists($username)) {
            throw new \InvalidArgumentException(sprintf('Username "%s" sudah dipakai. Untuk mengganti sandinya, pakai menu reset sandi di halaman admin.', UserRepository::normalizeUsername($username)));
        }
        $id = $this->users->create(['username' => $username, 'name' => $name, 'role' => 'admin', 'password' => $password, 'must_change_password' => true]);
        $this->audit->log(null, 'user.create', 'user', $id, ['username' => UserRepository::normalizeUsername($username), 'role' => 'admin', 'via' => 'console']);
        return $password;
    }
}
