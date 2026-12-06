<?php
declare(strict_types=1);

namespace App\Domain\Course;

use App\Infra\Db;

/** Otorisasi per kelas: siapa boleh melihat dan mengelola. */
final class CourseAccess
{
    /** @var array<string,?string> cache per request */
    private array $cache = [];

    public function __construct(private Db $db)
    {
    }

    /** @return 'admin'|'teacher'|'student'|null */
    public function roleIn(array $user, int $courseId): ?string
    {
        if (($user['role'] ?? null) === 'admin') {
            return 'admin';
        }
        $key = $user['id'] . ':' . $courseId;
        if (!array_key_exists($key, $this->cache)) {
            $role = $this->db->value('SELECT role FROM course_members WHERE course_id = ? AND user_id = ?', [$courseId, (int) $user['id']]);
            $this->cache[$key] = is_string($role) ? $role : null;
        }
        return $this->cache[$key];
    }

    public function canView(array $user, int $courseId): bool
    {
        return $this->roleIn($user, $courseId) !== null;
    }

    public function canManage(array $user, int $courseId): bool
    {
        return in_array($this->roleIn($user, $courseId), ['admin', 'teacher'], true);
    }
}
