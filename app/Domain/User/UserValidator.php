<?php
declare(strict_types=1);

namespace App\Domain\User;

/** Validasi data pengguna (tanpa akses DB; keunikan username dicek oleh pemanggil). */
final class UserValidator
{
    public const ROLES = ['admin', 'teacher', 'student'];

    /**
     * @param array<string,mixed> $input
     * @return array<string,string> field => pesan error
     */
    public static function validate(array $input, bool $requirePassword): array
    {
        $errors = [];
        $username = UserRepository::normalizeUsername((string) ($input['username'] ?? ''));
        if (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
            $errors['username'] = 'Username 3–50 karakter: huruf, angka, titik, garis bawah, atau tanda minus.';
        }
        if (trim((string) ($input['name'] ?? '')) === '' || mb_strlen(trim((string) $input['name'])) > 150) {
            $errors['name'] = 'Nama wajib diisi (maksimal 150 karakter).';
        }
        $email = trim((string) ($input['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Format email tidak valid.';
        }
        $password = (string) ($input['password'] ?? '');
        if (($requirePassword || $password !== '') && mb_strlen($password) < 8) {
            $errors['password'] = 'Password minimal 8 karakter.';
        }
        if (!in_array($input['role'] ?? '', self::ROLES, true)) {
            $errors['role'] = 'Peran tidak valid.';
        }
        return $errors;
    }

    public static function randomPassword(int $length = 10): string
    {
        // Tanpa karakter yang mirip (0/O, 1/l/I) agar mudah dibacakan ke siswa.
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }
}
