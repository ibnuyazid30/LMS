<?php
declare(strict_types=1);

namespace App\Domain\Course;

use App\Infra\Db;

/**
 * Enrol guru & siswa ke kelas, termasuk sinkronisasi lewat rombel.
 * Enrol dari rombel bertanda source='cohort' dan hanya dihapus otomatis jika
 * tidak lagi tercakup rombel lain yang terhubung ke kelas yang sama.
 */
final class EnrolmentService
{
    public function __construct(private Db $db)
    {
    }

    public function enrol(int $courseId, int $userId, string $role, string $source = 'manual'): void
    {
        if (!in_array($role, ['teacher', 'student'], true)) {
            throw new \DomainException('Peran kelas tidak valid.');
        }
        $accountRole = $this->db->value('SELECT role FROM users WHERE id = ?', [$userId]);
        if ($accountRole === null) {
            throw new \DomainException('Pengguna tidak ditemukan.');
        }
        if ($role === 'teacher' && $accountRole === 'student') {
            throw new \DomainException('Siswa tidak dapat menjadi guru kelas.');
        }
        if ($role === 'student' && $accountRole !== 'student') {
            throw new \DomainException('Hanya akun siswa yang dapat di-enrol sebagai siswa.');
        }
        $this->db->exec(
            "INSERT INTO course_members (course_id, user_id, role, source) VALUES (?, ?, ?, ?)
             ON CONFLICT (course_id, user_id) DO UPDATE SET role = EXCLUDED.role,
               source = CASE WHEN course_members.source = 'cohort' AND EXCLUDED.source <> 'cohort'
                             THEN EXCLUDED.source ELSE course_members.source END",
            [$courseId, $userId, $role, $source]
        );
    }

    public function unenrol(int $courseId, int $userId): void
    {
        $this->db->exec('DELETE FROM course_members WHERE course_id = ? AND user_id = ?', [$courseId, $userId]);
    }

    public function attachCohort(int $courseId, int $cohortId): int
    {
        return (int) $this->db->tx(function (Db $db) use ($courseId, $cohortId) {
            $db->exec('INSERT INTO course_cohorts (course_id, cohort_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$courseId, $cohortId]);
            return $db->exec(
                "INSERT INTO course_members (course_id, user_id, role, source)
                 SELECT ?, cm.user_id, 'student', 'cohort'
                 FROM cohort_members cm JOIN users u ON u.id = cm.user_id AND u.role = 'student'
                 WHERE cm.cohort_id = ?
                 ON CONFLICT (course_id, user_id) DO NOTHING",
                [$courseId, $cohortId]
            );
        });
    }

    public function isCohortAttached(int $courseId, int $cohortId): bool
    {
        return (bool) $this->db->value('SELECT 1 FROM course_cohorts WHERE course_id = ? AND cohort_id = ?', [$courseId, $cohortId]);
    }

    public function detachCohort(int $courseId, int $cohortId): void
    {
        $this->db->tx(function (Db $db) use ($courseId, $cohortId) {
            $db->exec('DELETE FROM course_cohorts WHERE course_id = ? AND cohort_id = ?', [$courseId, $cohortId]);
            $db->exec(
                "DELETE FROM course_members m
                 WHERE m.course_id = ? AND m.source = 'cohort'
                   AND m.user_id IN (SELECT user_id FROM cohort_members WHERE cohort_id = ?)
                   AND NOT EXISTS (
                     SELECT 1 FROM course_cohorts cc JOIN cohort_members o ON o.cohort_id = cc.cohort_id
                     WHERE cc.course_id = m.course_id AND o.user_id = m.user_id)",
                [$courseId, $cohortId]
            );
        });
    }

    public function addCohortMember(int $cohortId, int $userId): void
    {
        $this->db->tx(function (Db $db) use ($cohortId, $userId) {
            $db->exec('INSERT INTO cohort_members (cohort_id, user_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$cohortId, $userId]);
            $db->exec(
                "INSERT INTO course_members (course_id, user_id, role, source)
                 SELECT cc.course_id, u.id, 'student', 'cohort'
                 FROM course_cohorts cc JOIN users u ON u.id = ? AND u.role = 'student'
                 WHERE cc.cohort_id = ?
                 ON CONFLICT (course_id, user_id) DO NOTHING",
                [$userId, $cohortId]
            );
        });
    }

    public function removeCohortMember(int $cohortId, int $userId): void
    {
        $this->db->tx(function (Db $db) use ($cohortId, $userId) {
            $db->exec('DELETE FROM cohort_members WHERE cohort_id = ? AND user_id = ?', [$cohortId, $userId]);
            $db->exec(
                "DELETE FROM course_members m
                 WHERE m.user_id = ? AND m.source = 'cohort'
                   AND m.course_id IN (SELECT course_id FROM course_cohorts WHERE cohort_id = ?)
                   AND NOT EXISTS (
                     SELECT 1 FROM course_cohorts cc JOIN cohort_members o ON o.cohort_id = cc.cohort_id
                     WHERE cc.course_id = m.course_id AND o.user_id = m.user_id)",
                [$userId, $cohortId]
            );
        });
    }
}
