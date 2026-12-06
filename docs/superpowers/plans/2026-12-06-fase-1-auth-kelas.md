# Fase 1 — Auth, Peran, Pengguna, Rombel, Kelas, Enrol, Impor CSV

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fondasi LMS: aplikasi Slim yang berjalan di docker-compose, dengan login aman, manajemen pengguna/rombel/kelas/topik, enrol, impor CSV via background worker, dan seeder 1.700 siswa.

**Architecture:** Slim 4 + PHP-DI, Twig SSR + htmx. PDO murni dibungkus `App\Infra\Db`. Session di Redis (phpredis) di balik antarmuka `SessionStore` agar bisa dites. Antrean Redis sendiri (`App\Infra\Queue`) dengan worker CLI.

**Tech Stack:** PHP 8.3, slim/slim 4, slim/psr7, php-di/php-di 7, twig/twig 3, openspout/openspout 4, phpunit 11, PostgreSQL 16, Redis 7.

**Spec:** `docs/superpowers/specs/2026-12-06-lms-design.md`

## Global Constraints
- PHP 8.3, `declare(strict_types=1)` di setiap file, namespace `App\` → `app/`, `Tests\` → `tests/`.
- Semua query lewat prepared statement (`Db`), tidak ada interpolasi input ke SQL.
- UI bahasa Indonesia, mobile-first, tanpa build step. Aset vendor (htmx, Alpine, SortableJS) di `public/assets/vendor/`.
- Password: `PASSWORD_ARGON2ID` (parameter lewat `.env`: `ARGON_MEMORY_KIB`, `ARGON_TIME`, default 19456 / 2).
- Setiap POST wajib CSRF (field `_csrf` atau header `X-CSRF-Token`).
- Zona waktu default `Asia/Jakarta` (`APP_TIMEZONE`). Kolom waktu bertipe `timestamptz`.
- Peran: `admin`, `teacher`, `student`. Peran di kelas: `teacher`, `student`.
- CSV pengguna: `nama,username,email,password,peran,kelas,rombel` (peran dalam bahasa Indonesia `admin|guru|siswa`; `kelas`/`rombel` berupa kode yang dipisah `;`).

## Review Focus
1. CSV dari Excel: BOM UTF-8, pemisah `;` (Excel lokal Indonesia), baris kosong, spasi di sekitar nilai. Semuanya harus terbaca benar.
2. Username duplikat di dalam file CSV yang sama: baris kedua gagal dengan pesan jelas, baris lain tetap diproses.
3. Login dengan username berbeda kapitalisasi/spasi (`Budi ` vs `budi`) → dinormalisasi lowercase + trim.
4. Guru membuka URL kelas yang tidak diampunya → 403, bukan 500 atau data bocor.
5. Brute force login ke satu username dari banyak IP → dibatasi per username dan per IP.

---

### Task 1: Kerangka aplikasi, konfigurasi, Db, migrator, Docker

**Files:**
- Create: `composer.json`, `phpunit.xml`, `.env.example`, `.gitignore`, `bootstrap/app.php`, `bootstrap/container.php`, `public/index.php`, `bin/console`
- Create: `app/Infra/Config.php`, `app/Infra/Db.php`, `app/Infra/Migrator.php`, `app/Infra/RedisFactory.php`
- Create: `migrations/0001_core.sql`
- Create: `Dockerfile`, `docker-compose.yml`, `deploy/nginx/dev.conf`, `deploy/php/php.ini`, `deploy/php/www.conf`
- Test: `tests/Support/DbTestCase.php`, `tests/Integration/Infra/DbTest.php`, `tests/Integration/Infra/MigratorTest.php`

**Interfaces:**
- Produces: `Config::get(string $key, mixed $default = null): mixed` (dari env + `.env`), `Config::bool/int`.
- Produces: `Db` dengan `all(string $sql, array $p = []): array`, `one(...): ?array`, `value(...): mixed`, `exec(...): int`, `insert(string $table, array $row): int` (RETURNING id), `tx(callable $fn): mixed`, `pdo(): PDO`.
- Produces: `Migrator::run(): list<string>` (nama file yang diterapkan, dicatat di `schema_migrations`).
- Produces: `bin/console migrate|seed|worker|user:create`.
- Produces: `DbTestCase`: koneksi ke `DB_DATABASE_TEST`, migrasi sekali per proses, setiap tes di dalam transaksi yang di-rollback.

- [ ] Tes `DbTest::test_insert_returns_id_and_one_fetches_row`, `test_tx_rolls_back_on_exception`; `MigratorTest::test_run_is_idempotent` (run kedua mengembalikan `[]`).
- [ ] Jalankan, pastikan gagal.
- [ ] Implementasi. `0001_core.sql` berisi tabel: `users, cohorts, cohort_members, courses, course_members, course_cohorts, sections, jobs, audit_logs, settings` sesuai §6 spec (index: `users(username)` unique, `course_members(user_id)`, `cohort_members(user_id)`, `sections(course_id, position)`, `audit_logs(entity_type, entity_id)`, `audit_logs(created_at)`).
- [ ] `vendor/bin/phpunit` → PASS. Route `GET /health` → `ok`.
- [ ] Commit.

### Task 2: Session, CSRF, header keamanan, layout Twig

**Files:**
- Create: `app/Http/Session/SessionStore.php` (interface), `NativeSession.php`, `ArraySession.php`
- Create: `app/Http/Middleware/SessionMiddleware.php`, `CsrfMiddleware.php`, `SecurityHeadersMiddleware.php`
- Create: `app/Http/View.php` (Twig + global `csrf`, `user`, `flash`), `templates/layout.twig`, `public/assets/app.css`, `public/assets/app.js`
- Test: `tests/Support/HttpTestCase.php`, `tests/Integration/Http/CsrfTest.php`, `SecurityHeadersTest.php`

**Interfaces:**
- Produces: `SessionStore`: `get(string $k, mixed $d = null)`, `set`, `remove`, `regenerate(): void`, `destroy(): void`, `close(): void`, `flash(string $type, string $msg)`, `takeFlashes(): array`.
- Produces: `CsrfMiddleware` membaca token dari `_csrf` atau `X-CSRF-Token`; jika tidak cocok → 419 dengan halaman "Sesi kedaluwarsa".
- Produces: `HttpTestCase::request(string $method, string $uri, array $form = [], array $headers = []): ResponseInterface`, `actingAs(array $user)`; memakai `ArraySession`.

- [ ] Tes: POST tanpa token → 419; dengan token → bukan 419; respons HTML membawa `Content-Security-Policy`, `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`.
- [ ] Implementasi. CSP: `default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'`.
- [ ] PASS → commit.

### Task 3: Auth (login, logout, rate limit, ganti password wajib)

**Files:**
- Create: `app/Infra/RateLimiter.php`, `app/Infra/Audit.php`
- Create: `app/Domain/User/PasswordHasher.php`, `UserRepository.php`, `AuthService.php`, `AuthResult.php` (enum)
- Create: `app/Http/Middleware/AuthMiddleware.php`, `RoleMiddleware.php`, `app/Http/Controllers/AuthController.php`
- Create: `templates/auth/login.twig`, `templates/auth/change_password.twig`, `templates/dashboard.twig`
- Test: `tests/Integration/Auth/LoginTest.php`, `tests/Unit/RateLimiterTest.php`

**Interfaces:**
- Produces: `RateLimiter::attempt(string $key, int $max, int $windowSec): bool`, `clear(string $key)`, `availableIn(string $key): int`.
- Produces: `AuthService::attempt(string $username, string $password, string $ip): AuthResult` (`Ok|Invalid|Throttled|Inactive`) + `user(): ?array`.
- Produces: `UserRepository`: `find(int)`, `findByUsername(string)`, `create(array): int`, `update(int, array)`, `setPassword(int, string $plain, bool $mustChange)`, `paginate(array $filter, int $page, int $per = 50): array`.
- Produces: `Audit::log(?int $actorId, string $action, string $entityType, ?int $entityId, array $data = []): void`.
- Produces: session key `uid`; `AuthMiddleware` menaruh atribut request `user`; jika `must_change_password` → redirect `/akun/password`.
- Produces: `RoleMiddleware(string ...$roles)` → 403.

- [ ] Tes: login benar → redirect `/` dan session id di-regenerate; salah → pesan "Username atau password salah"; ` Budi ` login sebagai `budi`; 6 kali salah dalam 5 menit untuk username yang sama → `Throttled`; 30 kali per IP per 5 menit → `Throttled`; pengguna nonaktif → `Inactive`; `must_change_password` dipaksa ganti password; siswa membuka `/admin/pengguna` → 403.
- [ ] Implementasi. Limit: `login:u:{username}` 5/300s, `login:ip:{ip}` 30/300s. Login berhasil menghapus counter username. Rehash jika `needsRehash`.
- [ ] PASS → commit.

### Task 4: Admin pengguna (CRUD, reset password, nonaktifkan)

**Files:**
- Create: `app/Http/Controllers/Admin/UserController.php`, `app/Domain/User/UserValidator.php`
- Create: `templates/admin/users/index.twig`, `form.twig`
- Test: `tests/Integration/Admin/UserAdminTest.php`, `tests/Unit/UserValidatorTest.php`

**Interfaces:**
- Produces: `UserValidator::validate(array $input, ?int $ignoreId = null): array<string,string>` (field → pesan). Aturan: username `^[a-z0-9._-]{3,50}$`, unik; email opsional tetapi valid; password minimal 8; role valid.
- Routes: `GET /admin/pengguna` (cari + filter peran, paginasi), `GET|POST /admin/pengguna/baru`, `GET|POST /admin/pengguna/{id}`, `POST /admin/pengguna/{id}/reset-password` (tulis audit `user.password_reset`, set `must_change_password`).

- [ ] Tes: create valid → baris ada; username duplikat → error; reset password → hash berubah + audit tercatat; guru tidak bisa mengakses.
- [ ] Implementasi → PASS → commit.

### Task 5: Rombel, kelas, enrol, topik, otorisasi per kelas

**Files:**
- Create: `app/Domain/Course/CourseRepository.php`, `CohortRepository.php`, `EnrolmentService.php`, `CourseAccess.php`, `SectionRepository.php`
- Create: `app/Http/Controllers/Admin/CohortController.php`, `Admin/CourseController.php`, `CourseController.php` (halaman kelas untuk guru/siswa), `SectionController.php`
- Create: templates `admin/cohorts/*`, `admin/courses/*`, `course/show.twig`, `course/members.twig`
- Test: `tests/Integration/Course/EnrolmentTest.php`, `CourseAccessTest.php`, `SectionTest.php`

**Interfaces:**
- Produces: `CourseAccess::roleIn(array $user, int $courseId): ?string` (`admin` untuk admin, lalu `teacher|student|null`), `canView(...)`, `canManage(...)` (admin atau teacher kelas itu).
- Produces: `EnrolmentService`: `enrol(int $courseId, int $userId, string $role, string $source = 'manual')` (upsert), `unenrol(int $courseId, int $userId)`, `attachCohort(int $courseId, int $cohortId)` (enrol semua anggota sebagai student dengan source `cohort`), `detachCohort(...)` (hapus hanya yang source `cohort` dan tidak terhubung lewat rombel lain), `syncCohortMember(int $cohortId, int $userId)`.
- Produces: `SectionRepository::reorder(int $courseId, list<int> $sectionIds)`.
- Routes: `/admin/rombel…`, `/admin/kelas…` (CRUD, hapus kelas → audit `course.delete`), `/kelas/{id}`, `/kelas/{id}/anggota` (guru/admin: enrol manual via username, lampirkan rombel), `POST /kelas/{id}/topik`, `POST /kelas/{id}/topik/urutan` (htmx + SortableJS).
- Dashboard `/`: admin → ringkasan; guru/siswa → daftar kelas yang diikuti (satu query JOIN, tanpa N+1).

- [ ] Tes: lampirkan rombel 3 siswa → 3 enrol `cohort`; lepas rombel tidak menghapus enrol manual; siswa A buka kelas yang tidak diikuti → 403; guru kelas lain → 403 untuk `/kelas/{id}/anggota`; reorder topik menyimpan posisi 0..n.
- [ ] Implementasi → PASS → commit.

### Task 6: Antrean, worker, impor CSV pengguna & enrol

**Files:**
- Create: `app/Infra/Queue.php`, `app/Worker/Worker.php`, `app/Worker/JobHandler.php`, `app/Domain/Job/JobRepository.php`
- Create: `app/Domain/User/CsvReader.php`, `UserCsvImporter.php`, `app/Jobs/ImportUsersJob.php`
- Create: `app/Http/Controllers/Admin/ImportController.php`, `templates/admin/import/*.twig` (status dipoll htmx tiap 2 detik)
- Test: `tests/Unit/CsvReaderTest.php`, `tests/Integration/Import/UserCsvImporterTest.php`, `tests/Integration/Infra/QueueTest.php`, fixture `tests/fixtures/csv/*.csv`

**Interfaces:**
- Produces: `Queue::push(string $type, array $payload, int $delaySec = 0): string`, `reserve(int $timeoutSec): ?array{id,type,payload,attempts}`, `ack(array $job)`, `release(array $job, int $delaySec)`, `bury(array $job, string $error)`, `recoverStale(int $olderThanSec)`. Key Redis: `q:ready` (list), `q:processing` (list), `q:delayed` (zset), `q:dead` (list), `q:job:{id}` (hash).
- Produces: `JobHandler::handle(array $payload): void`; peta handler di `config/jobs.php`. Maksimal 3 percobaan, backoff 10/60 detik.
- Produces: `CsvReader::rows(string $path): \Generator<int $line, array<string,string>>`: deteksi BOM, deteksi delimiter `,`/`;`, header dinormalisasi lowercase, baris kosong dilewati.
- Produces: `UserCsvImporter::import(string $path, ?callable $progress = null): array{total:int,created:int,updated:int,failed:list<array{line:int,username:string,errors:list<string>}>}`. Username yang sudah ada → update nama/email/peran/kelas (password hanya diubah jika kolomnya diisi). Kelas/rombel yang tidak dikenal → baris gagal. Batch per 500 baris dalam satu transaksi. Hash password memakai argon2 dengan parameter yang sama.
- Produces: tabel `jobs` menyimpan status `queued|running|done|failed`, `progress`, `report`. Laporan baris gagal bisa diunduh sebagai CSV.

- [ ] Tes: CSV ber-BOM dan memakai `;` terbaca; duplikat username di dalam file → baris kedua gagal; peran `guru` dipetakan ke `teacher`; kode kelas tak dikenal → gagal dengan pesan "Kelas XYZ tidak ditemukan"; Queue: push → reserve → ack bersih; reserve tanpa ack → `recoverStale` mengembalikannya ke ready.
- [ ] Implementasi → PASS → commit.

### Task 7: Seeder, README dasar, verifikasi end-to-end di docker-compose

**Files:**
- Create: `app/Seed/DemoSeeder.php`, `README.md`
- Modify: `bin/console` (perintah `seed --siswa=1700`)

**Interfaces:**
- Produces: data seed: `admin` / `admin12345` (wajib ganti), guru `guru1..guru5`, siswa `siswa0001..siswa1700` (password `siswa123`, satu hash dipakai ulang supaya cepat), 20 rombel (`X-1..XII-…`) masing-masing 85 siswa, 20 kelas mapel (`MTK-X-1` …) yang masing-masing terhubung ke satu rombel dan satu guru. Seeder idempoten (`ON CONFLICT DO NOTHING`).

- [ ] `docker compose up -d`, `bin/console migrate`, `bin/console seed`, login sebagai admin/guru/siswa lewat curl (cek redirect dan halaman dashboard), impor CSV contoh lewat UI dan worker memprosesnya.
- [ ] Seluruh `vendor/bin/phpunit` PASS.
- [ ] Commit + push.
