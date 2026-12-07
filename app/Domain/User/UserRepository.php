<?php
declare(strict_types=1);

namespace App\Domain\User;

use App\Infra\Db;

final class UserRepository
{
    private const COLUMNS = 'id, username, email, name, role, is_active, must_change_password, last_login_at, created_at, session_epoch';

    public function __construct(private Db $db, private PasswordHasher $hasher)
    {
    }

    public static function normalizeUsername(string $username): string
    {
        return mb_strtolower(trim($username));
    }

    /** @return array<string,mixed>|null tanpa password_hash */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null termasuk password_hash */
    public function findByUsername(string $username): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE username = ?', [self::normalizeUsername($username)]);
    }

    /** @param array{username:string,name:string,role:string,password:string,email?:?string,must_change_password?:bool,is_active?:bool} $data */
    public function create(array $data): int
    {
        return $this->db->insert('users', [
            'username' => self::normalizeUsername($data['username']),
            'name' => trim($data['name']),
            'email' => ($data['email'] ?? '') !== '' ? trim((string) $data['email']) : null,
            'role' => $data['role'],
            'password_hash' => $this->hasher->hash($data['password']),
            'must_change_password' => $data['must_change_password'] ?? true,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /** @param array<string,mixed> $data kolom yang diizinkan: username, name, email, role, is_active */
    public function update(int $id, array $data): void
    {
        $allowed = array_intersect_key($data, array_flip(['username', 'name', 'email', 'role', 'is_active']));
        if (isset($allowed['username'])) {
            $allowed['username'] = self::normalizeUsername((string) $allowed['username']);
        }
        if (array_key_exists('email', $allowed) && trim((string) $allowed['email']) === '') {
            $allowed['email'] = null;
        }
        if ($allowed === []) {
            return;
        }
        $allowed['updated_at'] = new \DateTimeImmutable();
        $this->db->update('users', $allowed, ['id' => $id]);
    }

    /**
     * Ganti sandi dan naikkan session_epoch: semua sesi lain pengguna ini berakhir.
     * @return int epoch baru (simpan ke sesi yang ingin tetap masuk)
     */
    public function setPassword(int $id, string $plain, bool $mustChange): int
    {
        return (int) $this->db->value(
            'UPDATE users SET password_hash = ?, must_change_password = ?, session_epoch = session_epoch + 1, updated_at = now()
             WHERE id = ? RETURNING session_epoch',
            [$this->hasher->hash($plain), $mustChange ? 'true' : 'false', $id]
        );
    }

    /** Hash ulang sandi yang sama (parameter argon2 berubah) tanpa mengakhiri sesi. */
    public function rehash(int $id, string $plain): void
    {
        $this->db->exec('UPDATE users SET password_hash = ? WHERE id = ?', [$this->hasher->hash($plain), $id]);
    }

    public function touchLogin(int $id): void
    {
        $this->db->exec('UPDATE users SET last_login_at = now() WHERE id = ?', [$id]);
    }

    public function usernameExists(string $username, ?int $ignoreId = null): bool
    {
        return (bool) $this->db->value(
            'SELECT 1 FROM users WHERE username = ? AND id <> ?',
            [self::normalizeUsername($username), $ignoreId ?? 0]
        );
    }

    /**
     * @param array{q?:string,role?:string} $filter
     * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int}
     */
    public function paginate(array $filter, int $page, int $per = 50): array
    {
        $where = [];
        $params = [];
        if (($filter['q'] ?? '') !== '') {
            $where[] = '(username ILIKE ? OR name ILIKE ? OR email ILIKE ?)';
            $like = '%' . addcslashes((string) $filter['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if (in_array($filter['role'] ?? '', ['admin', 'teacher', 'student'], true)) {
            $where[] = 'role = ?';
            $params[] = $filter['role'];
        }
        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int) $this->db->value("SELECT count(*) FROM users $sqlWhere", $params);
        $pages = max(1, (int) ceil($total / $per));
        $page = min(max(1, $page), $pages);
        $items = $this->db->all(
            'SELECT ' . self::COLUMNS . " FROM users $sqlWhere ORDER BY role, name, id LIMIT ? OFFSET ?",
            [...$params, $per, ($page - 1) * $per]
        );
        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }
}
