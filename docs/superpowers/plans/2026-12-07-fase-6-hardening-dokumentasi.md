# Fase 6: Hardening Keamanan + Dokumentasi — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menutup celah keamanan yang tersisa (otorisasi semua rute, sesi setelah ganti sandi, CSRF/BREACH, bootstrap produksi tanpa akun demo) dan melengkapi dokumentasi untuk admin, guru, siswa, dan operator server.

**Architecture:** Satu tes matriks otorisasi yang mengenumerasi seluruh rute Slim menjadi penjaga permanen untuk anti-tujuan "siswa melihat milik orang lain". Hardening sesi memakai kolom `users.session_epoch` yang dibandingkan di `AuthMiddleware`. Logika operasional (buat admin, cek produksi, penjaga lingkungan) ada di `app/Ops/` dan diuji; `Console` hanya memanggilnya. Dokumentasi berbentuk Markdown di `docs/`, dijaga oleh tes tautan dan nama perintah.

**Tech Stack:** PHP 8.3, Slim 4, PHPUnit, PostgreSQL 16, Redis 7, nginx 1.24, systemd.

**Spec:** `docs/superpowers/specs/2026-12-06-lms-design.md` (§1 anti-tujuan, §5.2, §9 Keamanan, §11 Fase 6)

## Global Constraints

- Teks UI bahasa Indonesia di template; kode berbahasa Inggris (spec §12).
- Tidak ada dependensi Composer/JS baru.
- CSRF token di semua POST, termasuk htmx via header (spec §9).
- Cookie session `HttpOnly; Secure; SameSite=Lax` (spec §5.2).
- Rate limit login per username+IP dan per IP; password argon2id (spec §9).
- Setiap commit diakhiri trailer `Co-Authored-By`/`Claude-Session` sesi ini.

## Review Focus

1. Siswa sedang ujian lalu admin mereset sandinya → permintaan autosave berikutnya mendapat 401 JSON (bukan 500), jawaban yang sudah tersimpan tetap ada, dan setelah login ulang siswa melanjutkan attempt yang sama (Task 2).
2. Tab yang dibuka sebelum deploy masih memegang token CSRF mentah → POST tetap diterima setelah masking diterapkan (Task 2).
3. Pengguna mengganti sandinya sendiri → sesi yang sedang dipakai tetap masuk, sesi lain (perangkat lain) berakhir (Task 2).
4. `security:check` pada konfigurasi produksi yang benar tanpa akun demo → semua lulus, tanpa positif palsu (Task 3).
5. `admin:create` dengan username yang sudah ada → ditolak, sandi akun lama tidak berubah (Task 3).

---

### Task 1: Matriks otorisasi seluruh rute + perbaikan celah yang ditemukan

**Files:**
- Create: `tests/Integration/Http/AuthorizationMatrixTest.php`
- Modify: controller/repository yang terbukti bocor (sesuai temuan tes)

**Interfaces:**
- Consumes: `HttpTestCase` (`get`, `post`, `actingAs`, `createUser`), `QuizFixtures`, `$this->app->getRouteCollector()->getRoutes()`.
- Produces: tidak ada API baru. Rute baru di masa depan wajib diklasifikasikan di tes ini.

- [ ] **Step 1: Tulis tes matriks.** Fixture: kelas A dan B, masing-masing dengan guru, siswa ter-enrol, topik, materi dokumen, kuis dengan satu slot, kategori soal + soal (versi), attempt milik siswanya, job impor soal; satu rombel; seorang guru luar. Pengganti parameter rute ditentukan oleh nama parameter dan pola: `{id}` = kelas (di `/kelas`) atau pengguna/kelas/rombel (di `/admin`); `{qid}` = kuis bila pola memuat `/kuis/`, soal bila memuat `/bank-soal/`; `{cid}` = kategori di `/bank-soal/`, rombel di `/rombel/`; `{sid}`, `{mid}`, `{slid}`, `{aid}`, `{vid}`, `{jid}`, `{uid}` dari fixture; `{slot}`=1, `{area}`=`questiontext`, `{file}`=`x.png`. Klasifikasi: PUBLIC (`/health`, `/login`, `/konten/...`), ANY_USER (`/`, `/logout`, `/akun/password`), ADMIN (`/admin/...`), COURSE_STUDENT (GET kelas, GET materi/unduh/pdf, GET kuis, POST mulai, GET nilai), COURSE_TEACHER (sisa `/kelas/...`), ATTEMPT (`/attempt/...`; `POST /attempt/{aid}/nilai/{slot}` khusus guru). Sidik jari DB = md5 isi tabel `courses, sections, course_items, materials, quizzes, quiz_slots, question_categories, questions, question_versions, course_members, course_cohorts, cohort_members, quiz_attempts, attempt_answers, users`. Tes:
  - `test_every_route_is_classified` — daftar rute yang tidak terklasifikasi kosong.
  - `test_anonymous_is_sent_to_login` — semua rute non-PUBLIC → 302 `Location: /login`.
  - `test_non_admin_cannot_reach_admin` — guru & siswa → 403 untuk semua rute `/admin`.
  - `test_outsider_teacher_cannot_touch_course` — guru luar, semua rute `/kelas/{A}` dengan ID milik A → status 403/404, sidik jari tidak berubah.
  - `test_student_cannot_use_teacher_routes` — siswa A, semua COURSE_TEACHER & `POST /attempt/{aid}/nilai/{slot}` → 403/404, sidik jari tetap.
  - `test_teacher_cannot_reach_other_course_resources_via_own_course` — guru A, rute `/kelas/{A}/...` dengan ID sumber daya milik B (materi, kuis, slot, topik, kategori, soal, versi, attempt, job, anggota) → 403/404, sidik jari tetap.
  - `test_teacher_cannot_open_other_course_attempts` — guru B pada semua rute `/attempt/{aid A}` → 403/404.
- [ ] **Step 2: Jalankan** `vendor/bin/phpunit tests/Integration/Http/AuthorizationMatrixTest.php`. Expected: tes klasifikasi dan anonim lulus; kegagalan (bila ada) menunjuk rute bocor konkret. Catat setiap rute bocor di ledger.
- [ ] **Step 3: Perbaiki tiap celah** di sumber datanya: query pemuat sumber daya wajib menyaring `course_id` dari URL (atau mengembalikan 404). Satu perbaikan per kebocoran; tes matriks adalah RED-nya.
- [ ] **Step 4: Jalankan tes matriks + suite penuh.** Expected: semua lulus.
- [ ] **Step 5: Commit** `Fase 6 T1: matriks otorisasi seluruh rute (+ perbaikan)`.

### Task 2: Sesi dan CSRF

**Files:**
- Create: `migrations/0005_security.sql`, `app/Http/Csrf.php`, `tests/Integration/Auth/SessionHardeningTest.php`
- Modify: `app/Domain/User/UserRepository.php` (COLUMNS + `setPassword`), `app/Http/Middleware/AuthMiddleware.php`, `app/Http/Controllers/AuthController.php` (login, changePassword), `app/Http/Middleware/SessionMiddleware.php` (share token tersamar), `app/Http/Middleware/CsrfMiddleware.php`, `tests/Integration/Http/CsrfTest.php`

**Interfaces:**
- Produces: kolom `users.session_epoch int NOT NULL DEFAULT 0`; `UserRepository::setPassword(int $id, string $plain, bool $mustChange): int` (mengembalikan epoch baru, menaikkan epoch +1); kunci session `epoch`; `Csrf::mask(string $token): string`, `Csrf::matches(string $expected, string $given): bool` (menerima bentuk tersamar dan mentah).

- [ ] **Step 1: Tes gagal** di `SessionHardeningTest`:
  - `test_admin_password_reset_ends_other_sessions` — siswa login (session menyimpan `uid`,`epoch`), admin reset sandi → GET `/` siswa → 302 `/login`.
  - `test_reset_during_exam_returns_json_401_and_answers_survive` — siswa mulai attempt, simpan jawaban, admin reset; `POST /attempt/{aid}/simpan` dengan `Accept: application/json` → 401 JSON; jawaban tersimpan masih di DB; login ulang → `GET /attempt/{aid}` 200 dan attempt sama.
  - `test_own_password_change_keeps_current_session` — ganti sandi sendiri → GET `/` 200; session lain dengan epoch lama (ArraySession kedua) → 302 `/login`.
  - `test_password_change_is_throttled` — 5 kali sandi lama salah → percobaan ke-6 status 429 dan sandi tidak berubah walau sandi lama benar.
  - Di `CsrfTest`: `test_rendered_token_differs_per_response_and_is_accepted` (dua render meta `csrf-token` berbeda, keduanya diterima), `test_raw_session_token_still_accepted`, `test_tampered_masked_token_rejected` (419).
- [ ] **Step 2: Jalankan** kedua file tes. Expected: FAIL (session tidak berakhir; token identik).
- [ ] **Step 3: Implementasi.** Migrasi menambah kolom. `setPassword` = `UPDATE ... SET session_epoch = session_epoch + 1 ... RETURNING session_epoch`. Login menyimpan `epoch` user. `AuthMiddleware`: `(int) ($session->get('epoch') ?? 0) !== (int) $user['session_epoch']` → destroy + unauthenticated (JSON 401 tetap via jalur yang ada). `changePassword`: `RateLimiter` kunci `pwchange:u:{id}`, maks 5 per 300 dtk, hanya kegagalan yang dihitung, 429 dengan pesan Indonesia; setelah sukses set `epoch` session ke nilai baru. `Csrf::mask`: pad acak sepanjang token, keluaran `base64url(pad . (pad XOR token))`; `matches` mencoba unmask bila panjangnya cocok, lalu `hash_equals`, juga menerima token mentah. `SessionMiddleware` membagikan `Csrf::mask($token)`.
- [ ] **Step 4: Jalankan** tes Task 2 + suite penuh. Expected: lulus.
- [ ] **Step 5: Commit** `Fase 6 T2: sesi berakhir setelah ganti/reset sandi, throttle ganti sandi, token CSRF tersamar`.

### Task 3: Operasi produksi yang aman

**Files:**
- Create: `app/Ops/AdminAccount.php`, `app/Ops/ProductionCheck.php`, `app/Ops/EnvGuard.php`, `deploy/systemd/lms-worker.service`, `tests/Integration/Ops/AdminAccountTest.php`, `tests/Integration/Ops/ProductionCheckTest.php`, `tests/Unit/EnvGuardTest.php`
- Modify: `app/Console/Console.php` (perintah `admin:create`, `security:check`; penjaga di `seed` dan `loadtest:prepare`; `public function names(): array`), `deploy/nginx/production.conf` (HSTS di setiap lokasi yang punya `add_header`), `tests/Unit/NginxConfigTest.php`, `.env.example`

**Interfaces:**
- Produces: `AdminAccount::create(string $username, string $name): string` (sandi acak 14 karakter, `must_change_password=true`, audit `user.create`; `\InvalidArgumentException` bila username dipakai atau tidak valid); `ProductionCheck::run(): list<array{ok:bool,item:string,hint:string}>`; `EnvGuard::refuseInProduction(Config $config, bool $force, string $what): void` (melempar `\RuntimeException` berbahasa Indonesia); `Console::names(): list<string>` (dipakai Task 4).

- [ ] **Step 1: Tes gagal:**
  - `AdminAccountTest::test_creates_admin_with_forced_change` (peran admin, aktif, wajib ganti, sandi yang dikembalikan lolos verify, ada audit).
  - `AdminAccountTest::test_existing_username_is_refused_and_untouched` (hash lama sama persis).
  - `ProductionCheckTest::test_good_production_config_passes` — Config produksi benar (`APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` 48 karakter acak, `SESSION_SECURE_COOKIE=true`, `APP_URL=https://…`), satu admin aktif tanpa akun demo → semua `ok`.
  - `ProductionCheckTest::test_flags_each_bad_setting` — data provider per butir: debug true, APP_KEY contoh/pendek, cookie tidak secure, APP_URL http, akun demo `admin`/`admin12345`, `guru1`/`guru12345`, `siswa0001`/`siswa123`, tidak ada admin aktif → butir terkait `ok=false`.
  - `EnvGuardTest`: produksi tanpa force → exception; dengan force atau env lokal → tidak.
  - `NginxConfigTest::test_hsts_on_every_https_location_with_headers`.
- [ ] **Step 2: Jalankan** tes tersebut. Expected: FAIL (kelas belum ada; HSTS hilang di lokasi).
- [ ] **Step 3: Implementasi.** Cek akun demo memakai `password_verify` hanya pada tiga username contoh. Console: `admin:create --username= --nama=` mencetak sandi sekali; `security:check` mencetak ✓/✗ per butir dan exit 1 bila ada yang gagal; `seed` dan `loadtest:prepare` memanggil `EnvGuard` dengan opsi `--paksa`. Unit systemd: `User=www-data`, `WorkingDirectory=/var/www/lms`, `ExecStart=/usr/bin/php bin/console worker --max-jobs=1000`, `Restart=always`, `RestartSec=2`.
- [ ] **Step 4: Jalankan** tes Task 3 + `nginx -t` pada salinan sementara + suite penuh. Expected: lulus.
- [ ] **Step 5: Commit** `Fase 6 T3: admin:create, security:check, penjaga seed di produksi, HSTS, unit systemd worker`.

### Task 4: Dokumentasi lengkap

**Files:**
- Create: `docs/instalasi-produksi.md`, `docs/keamanan.md`, `docs/panduan-admin.md`, `docs/panduan-guru.md`, `docs/panduan-siswa.md`, `tests/Unit/DocsTest.php`
- Modify: `README.md` (Fase 6 ✅, bagian "Dokumentasi" berisi tautan semua dokumen, Produksi ringkas merujuk instalasi + `admin:create` + `security:check`, tabel perintah konsol lengkap)

**Interfaces:**
- Consumes: `Console::names()` (Task 3).

- [ ] **Step 1: Tes gagal** `DocsTest`: `test_relative_links_resolve` (semua tautan relatif di `README.md` dan `docs/*.md` menunjuk file yang ada) dan `test_console_commands_mentioned_exist` (setiap `bin/console <nama>` di README/docs ada di `Console::names()`), `test_readme_links_every_guide` (README menautkan kelima dokumen baru dan `docs/tuning.md`).
- [ ] **Step 2: Jalankan.** Expected: FAIL (dokumen belum ada).
- [ ] **Step 3: Tulis dokumen.** Instalasi produksi dari nol di Ubuntu 24.04 (paket, PostgreSQL + `pg_stat_statements`, PgBouncer userlist, Redis, PHP-FPM, nginx + certbot webroot, `.env`, migrate, `admin:create`, unit systemd worker, `security:check`, cron backup, pembaruan). Keamanan: model ancaman dari anti-tujuan spec dan kontrol yang menjawabnya, daftar periksa operator, cara membaca `audit_logs`, pelaporan insiden. Panduan admin/guru/siswa: alur tugas nyata sesuai UI yang ada (nama tombol diambil dari template), termasuk daftar periksa hari ujian.
- [ ] **Step 4: Jalankan** `DocsTest` + suite penuh. Expected: lulus.
- [ ] **Step 5: Commit** `Fase 6 T4: dokumentasi lengkap (instalasi, keamanan, panduan admin/guru/siswa)` dan push.
