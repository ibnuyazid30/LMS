<?php
declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\Course\CourseRepository;
use App\Domain\Course\EnrolmentService;
use App\Infra\Db;

/**
 * Impor pengguna massal dari CSV: nama,username,email,password,peran,kelas,rombel.
 * Setiap baris berdiri sendiri: baris yang gagal dilaporkan tanpa membatalkan baris lain.
 */
final class UserCsvImporter
{
    public const BATCH = 500;

    private const ALIASES = [
        'name' => 'nama', 'nama lengkap' => 'nama', 'role' => 'peran', 'class' => 'kelas', 'course' => 'kelas',
        'kode kelas' => 'kelas', 'cohort' => 'rombel', 'password awal' => 'password', 'kata sandi' => 'password',
    ];
    private const ROLES = [
        'siswa' => 'student', 'student' => 'student', 'murid' => 'student',
        'guru' => 'teacher', 'teacher' => 'teacher', 'admin' => 'admin',
    ];

    public function __construct(
        private Db $db,
        private PasswordHasher $hasher,
        private EnrolmentService $enrolment,
        private CsvReader $reader,
    ) {
    }

    /**
     * @param (callable(int $processed):void)|null $progress
     * @return array{total:int,created:int,updated:int,failed:list<array{line:int,username:string,errors:list<string>}>}
     */
    public function import(string $path, ?callable $progress = null): array
    {
        $header = array_map(fn ($h) => self::ALIASES[$h] ?? $h, $this->reader->header($path));
        $missing = array_diff(['nama', 'username'], $header);
        if ($missing) {
            throw new \DomainException('Kolom wajib tidak ada: ' . implode(', ', $missing));
        }
        $courses = $this->codeMap('courses');
        $cohorts = $this->codeMap('cohorts');
        $report = ['total' => 0, 'created' => 0, 'updated' => 0, 'failed' => []];
        $seen = [];
        $batch = [];
        foreach ($this->reader->rows($path) as $line => $raw) {
            $row = [];
            foreach ($raw as $k => $v) {
                $row[self::ALIASES[$k] ?? $k] = $v;
            }
            $batch[$line] = $row;
            if (count($batch) >= self::BATCH) {
                $this->processBatch($batch, $courses, $cohorts, $seen, $report);
                $batch = [];
                $progress && $progress($report['total']);
            }
        }
        if ($batch) {
            $this->processBatch($batch, $courses, $cohorts, $seen, $report);
        }
        $progress && $progress($report['total']);
        return $report;
    }

    /** @param array<int,array<string,string>> $batch */
    private function processBatch(array $batch, array $courses, array $cohorts, array &$seen, array &$report): void
    {
        $usernames = array_values(array_unique(array_filter(array_map(
            fn ($r) => UserRepository::normalizeUsername($r['username'] ?? ''),
            $batch
        ))));
        $existing = [];
        if ($usernames) {
            foreach ($this->db->all(
                'SELECT id, username, role FROM users WHERE username IN (' . Db::placeholders(count($usernames)) . ')',
                $usernames
            ) as $u) {
                $existing[$u['username']] = $u;
            }
        }
        $this->db->tx(function () use ($batch, $courses, $cohorts, &$seen, &$report, $existing) {
            foreach ($batch as $line => $row) {
                $report['total']++;
                $username = UserRepository::normalizeUsername($row['username'] ?? '');
                [$errors, $data] = $this->validateRow($row, $username, $existing[$username] ?? null, $courses, $cohorts);
                if ($username !== '' && isset($seen[$username])) {
                    array_unshift($errors, sprintf('Username duplikat di dalam file (sudah ada di baris %d).', $seen[$username]));
                }
                if ($username !== '' && !isset($seen[$username])) {
                    $seen[$username] = $line;
                }
                if ($errors) {
                    $report['failed'][] = ['line' => $line, 'username' => $username, 'errors' => $errors];
                    continue;
                }
                try {
                    $created = $this->db->tx(fn () => $this->apply($data, $existing[$username] ?? null));
                    $report[$created ? 'created' : 'updated']++;
                } catch (\Throwable $e) {
                    $report['failed'][] = ['line' => $line, 'username' => $username, 'errors' => ['Gagal disimpan: ' . $e->getMessage()]];
                }
            }
        });
    }

    /** @return array{0:list<string>,1:array<string,mixed>} */
    private function validateRow(array $row, string $username, ?array $existing, array $courses, array $cohorts): array
    {
        $errors = [];
        if ($username === '') {
            $errors[] = 'Username wajib diisi.';
        } elseif (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
            $errors[] = 'Username tidak valid (3–50 karakter: huruf, angka, titik, garis bawah, minus).';
        }
        $name = $row['nama'] ?? '';
        if ($name === '' && $existing === null) {
            $errors[] = 'Nama wajib diisi.';
        } elseif (mb_strlen($name) > 150) {
            $errors[] = 'Nama maksimal 150 karakter.';
        }
        $email = $row['email'] ?? '';
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = "Email \"$email\" tidak valid.";
        }
        $roleRaw = mb_strtolower($row['peran'] ?? '');
        $role = $roleRaw === '' ? ($existing['role'] ?? null) : (self::ROLES[$roleRaw] ?? null);
        if ($roleRaw !== '' && $role === null) {
            $errors[] = "Peran \"{$row['peran']}\" tidak dikenal (gunakan siswa, guru, atau admin).";
        } elseif ($role === null) {
            $errors[] = 'Peran wajib diisi untuk pengguna baru.';
        }
        $password = $row['password'] ?? '';
        if ($existing === null && $password === '') {
            $errors[] = 'Password awal wajib diisi untuk pengguna baru.';
        } elseif ($password !== '' && mb_strlen($password) < 8) {
            $errors[] = 'Password minimal 8 karakter.';
        }
        $courseIds = [];
        foreach ($this->splitCodes($row['kelas'] ?? '') as $code) {
            isset($courses[$code]) ? $courseIds[] = $courses[$code] : $errors[] = "Kelas $code tidak ditemukan";
        }
        $cohortIds = [];
        foreach ($this->splitCodes($row['rombel'] ?? '') as $code) {
            isset($cohorts[$code]) ? $cohortIds[] = $cohorts[$code] : $errors[] = "Rombel $code tidak ditemukan";
        }
        if ($cohortIds && $role !== null && $role !== 'student') {
            $errors[] = 'Rombel hanya dapat diisi untuk siswa.';
        }
        return [$errors, [
            'username' => $username, 'name' => $name, 'email' => $email, 'role' => $role,
            'password' => $password, 'courses' => $courseIds, 'cohorts' => $cohortIds,
        ]];
    }

    /** @return bool true jika pengguna baru dibuat */
    private function apply(array $d, ?array $existing): bool
    {
        if ($existing === null) {
            $id = $this->db->insert('users', [
                'username' => $d['username'],
                'name' => $d['name'],
                'email' => $d['email'] !== '' ? $d['email'] : null,
                'role' => $d['role'],
                'password_hash' => $this->hasher->hash($d['password']),
                'must_change_password' => true,
            ]);
        } else {
            $id = (int) $existing['id'];
            $set = ['role' => $d['role'], 'updated_at' => new \DateTimeImmutable()];
            if ($d['name'] !== '') {
                $set['name'] = $d['name'];
            }
            if ($d['email'] !== '') {
                $set['email'] = $d['email'];
            }
            if ($d['password'] !== '') {
                $set['password_hash'] = $this->hasher->hash($d['password']);
                $set['must_change_password'] = true;
            }
            $this->db->update('users', $set, ['id' => $id]);
            if ($d['password'] !== '') {
                // Sama dengan reset sandi oleh admin: semua sesi lama pengguna ini berakhir.
                $this->db->exec('UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?', [$id]);
            }
        }
        $courseRole = $d['role'] === 'student' ? 'student' : 'teacher';
        foreach ($d['courses'] as $courseId) {
            $this->enrolment->enrol($courseId, $id, $courseRole, 'csv');
        }
        foreach ($d['cohorts'] as $cohortId) {
            $this->enrolment->addCohortMember($cohortId, $id);
        }
        return $existing === null;
    }

    /** @return list<string> */
    private function splitCodes(string $value): array
    {
        $parts = preg_split('/[;,|]+/', $value) ?: [];
        return array_values(array_unique(array_filter(array_map(
            fn ($c) => CourseRepository::normalizeCode($c),
            $parts
        ))));
    }

    /** @return array<string,int> kode => id */
    private function codeMap(string $table): array
    {
        $map = [];
        foreach ($this->db->all('SELECT id, code FROM ' . Db::ident($table)) as $r) {
            $map[$r['code']] = (int) $r['id'];
        }
        return $map;
    }
}
