# Fase 5: Optimasi + Load Test 1.700 VU — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membuktikan dengan load test k6 bahwa ujian serentak 1.700 siswa berjalan dengan p95 < 500 ms, error < 0,5%, dan tanpa jawaban hilang, lalu menuliskan konfigurasi produksi dan `docs/tuning.md`.

**Architecture:** Perintah konsol `loadtest:prepare` membuat kuis ujian beban yang deterministik di kelas UJIAN-BERSAMA. Skrip k6 (`loadtest/exam.js`) mensimulasikan siswa login, mengerjakan, autosave, pindah halaman, dan mengirim, dengan jawaban yang bisa dihitung ulang (`AnswerKey`). `loadtest:verify` membandingkan isi database dengan jawaban yang seharusnya. Optimasi dilakukan berdasarkan hasil ukur (pg_stat_statements, log lambat, ringkasan k6), bukan tebakan.

**Tech Stack:** k6 (biner dari rilis GitHub, dipasang di luar repo), PHP 8.3 / Slim 4, PostgreSQL 16 + PgBouncer 1.22 (transaction), Redis 7, Nginx + PHP-FPM.

**Spec:** `docs/superpowers/specs/2026-12-06-lms-design.md` (§1, §5.1, §10, §11)

## Global Constraints

- Target: **1.700 VU**, **p95 < 500 ms**, **error < 0,5%**, **tanpa jawaban hilang**, server **4 vCPU / 8 GB**.
- Autosave tetap **langsung ke PostgreSQL** dengan satu UPSERT; buffer Redis **hanya jika load test membuktikan perlu**.
- Autosave server: session dibaca lalu `session_write_close()` sebelum kerja lain (§5.1 langkah 4).
- `synchronous_commit` tetap `on` (jawaban yang sudah dibalas "tersimpan" tidak boleh hilang saat server mati).
- Aset statis: `Cache-Control: immutable` + gzip; **halaman siswa < 100 KB**.
- Hasil dibuktikan dengan k6 di `loadtest/` dan dokumen `docs/tuning.md`.
- Teks UI/dokumen bahasa Indonesia, kode bahasa Inggris. Tidak ada model/nama asisten di repo.

## Review Focus

1. Autosave terakhir tiba bersamaan dengan worker yang memfinalisasi attempt yang sama (deadline) saat beban puncak → jawaban dalam grace tidak hilang (dibuktikan oleh `loadtest:verify` pada run penuh, Task 4).
2. Badai login: 1.700 login dalam beberapa menit, argon2id menghabiskan CPU → login melambat tetapi tidak error, dan halaman ujian siswa lain tetap < 500 ms p95 (dipisah per tag di ringkasan k6, Task 4).
3. Pool PgBouncer penuh → permintaan antre, bukan gagal; `max_client_conn` cukup untuk semua worker PHP-FPM + worker (Task 3, dicek di Task 4).
4. Dua permintaan dari siswa yang sama bersamaan (autosave keepalive + pindah halaman) → lock session tidak membuat salah satunya menunggu lama (Task 1: autosave melepas lock).
5. Jawaban "draf" lama yang tiba setelah jawaban final dari pindah halaman → final menang (k6 mengirim draf lalu final; diverifikasi Task 4).

---

### Task 1: Jalur panas autosave dan anggaran halaman

**Files:**
- Modify: `app/Http/Controllers/AttemptController.php` (saveJson), `app/Http/Session/ArraySession.php` (`wasClosed()`)
- Test: `tests/Integration/Quiz/AttemptHttpTest.php` (tambah), `tests/Integration/PageBudgetTest.php` (baru)

**Interfaces:**
- Produces: `ArraySession::wasClosed(): bool` (khusus tes).

- [ ] Tes `test_autosave_releases_session_lock_before_saving`: POST `/attempt/{aid}/simpan` (JSON, header CSRF) → 200 dan `wasClosed()` true. RED dulu.
- [ ] `saveJson` memanggil `$this->session->close()` sebelum `service->save()` (setelah CSRF dan auth selesai). GREEN.
- [ ] Tes `PageBudgetTest`: halaman login, halaman kelas siswa, halaman attempt (kuis 5 soal PG/halaman) — HTML ditambah semua `/assets/...` yang dirujuk (`<script src>`, `<link href>`, tanpa query string), masing-masing di-`gzencode(..., 5)`, totalnya **< 100 × 1024 byte**. Tes ini penjaga (bisa langsung lulus; catat di ledger).
- [ ] Suite penuh hijau → commit.

### Task 2: Perangkat load test (prepare, kunci jawaban, verify, skrip k6)

**Files:**
- Create: `app/LoadTest/AnswerKey.php`, `app/LoadTest/ExamFixture.php`, `app/LoadTest/Verifier.php`, `loadtest/exam.js`, `loadtest/README.md`
- Modify: `app/Console/Console.php` (perintah `loadtest:prepare`, `loadtest:verify`)
- Test: `tests/Unit/AnswerKeyTest.php`, `tests/Integration/LoadTest/LoadTestTest.php`

**Interfaces:**
- `AnswerKey::number(string $username): int` — angka di username (`siswa0042` → 42).
- `AnswerKey::final(string $username, array $layoutSlot): array` dan `AnswerKey::draft(...)`: respons ternormalisasi. Dengan `k = number + slot` (draf memakai `k + 1`):
  - multichoice (single): `['answer' => (string) (k % count(order))]`
  - truefalse: `['answer' => ['false', 'true'][k % 2]]`
  - shortanswer / numerical: `['answer' => (string) k]`
  - essay: `['answer' => "Esai k"]`
- `ExamFixture::prepare(int $students = 1700): array{course_id:int, quiz_id:int, questions:int}` — idempoten: kelas UJIAN-BERSAMA (dibuat seeder), kategori "Load test", 30 soal (18 PG 4 opsi, 4 B/S, 4 isian singkat, 2 numerik, 2 esai), kuis "Ujian Beban (load test)" 5 soal/halaman, 45 menit, acak soal & jawaban, tab_policy `log`, review nilai setelah dikirim. Menghapus attempt lama kuis itu (dan `quiz_grades`, meta Redis) agar run bisa diulang.
- `Verifier::verify(int $quizId): array{attempts:int, submitted:int, graded:int, in_progress:int, expected:int, missing:int, wrong:int, examples:list<string>}` — `expected` = jumlah slot non-deskripsi semua attempt yang sudah dikirim; `missing`/`wrong` dibandingkan dengan `AnswerKey::final`.
- Konsol: `loadtest:prepare [--siswa=1700]` mencetak JSON `{course_id, quiz_id}`; `loadtest:verify --kuis=ID` mencetak JSON dan keluar dengan kode 1 bila `missing + wrong + in_progress > 0` atau `graded < submitted`.
- `loadtest/exam.js` (env: `BASE_URL`, `COURSE_ID`, `QUIZ_ID`, `VUS=1700`, `RAMP=180`, `THINK=20`): satu VU = `siswa%04d` ke-`__VU`, satu iterasi. Alur: jeda acak 0..RAMP → GET/POST `/login` (5% salah kata sandi dulu) → GET kelas → GET kuis → POST `/mulai` → tiap halaman: GET halaman, baca input `q[slot][answer]`, jeda, POST `/simpan` JSON draf (seq `Date.now()`, kadang event `tab_hidden`), jeda, POST `/halaman` jawaban final + `goto` → GET ringkasan → POST `/kirim` → GET tinjau. Aturan JS sama dengan `AnswerKey` (radio: nilai diurutkan, pilih indeks `k % n`). Threshold: `http_req_failed: rate<0.005`, `http_req_duration: p(95)<500`; tag `name` per jenis permintaan; counter `exam_submitted`.

- [ ] `AnswerKeyTest`: angka username, keempat tipe untuk final dan draf, draf ≠ final. RED → implementasi → GREEN.
- [ ] `LoadTestTest`: `prepare` dua kali → 1 kuis, 30 slot, 6 halaman (layout attempt), attempt lama terhapus. Tiga siswa: A menyimpan semua final lewat `AttemptService::save` lalu `submit`; B sama tetapi satu slot dibiarkan draf; C tidak mengisi satu slot. Setelah `AttemptGrader::grade` → `verify` = `{attempts:3, submitted:3, graded:3, expected:3×30, missing:1, wrong:1}`. RED → implementasi → GREEN.
- [ ] Pasang k6 di luar repo (`/usr/local/bin/k6`), uji `exam.js` dengan `VUS=5 RAMP=5 THINK=1` ke server dev, lalu `loadtest:verify` → semua 0. Commit.

### Task 3: Konfigurasi produksi untuk 4 vCPU / 8 GB

**Files:**
- Create: `deploy/nginx/production.conf`, `deploy/postgres/postgresql.conf`
- Modify: `deploy/php/www.conf`, `deploy/php/php.ini`, `deploy/pgbouncer/pgbouncer.ini`, `deploy/redis/redis.conf`, `deploy/nginx/dev.conf` (komentar rujukan)

Nilai awal (disetel ulang di Task 4 berdasarkan hasil ukur, perubahan dicatat sebagai ruling):
- PHP-FPM `pm = static`, `pm.max_children` dihitung dari RAM (≈ 40 MB/worker) dan CPU: mulai 32; `pm.max_requests = 2000`; OPcache `validate_timestamps=0`, `memory_consumption=128`, `realpath_cache_size=4096K`.
- PostgreSQL (berbagi server dengan app): `max_connections=100`, `shared_buffers=2GB`, `effective_cache_size=5GB`, `work_mem=8MB`, `wal_buffers=16MB`, `checkpoint_completion_target=0.9`, `max_wal_size=2GB`, `random_page_cost=1.1`, `synchronous_commit=on`, `shared_preload_libraries=pg_stat_statements`, `log_min_duration_statement=200`.
- PgBouncer `default_pool_size` = 2 × vCPU + cadangan (mulai 20), `max_client_conn=2000`.
- Nginx: HTTPS, `http2`, gzip, `/assets/` immutable 1 tahun, `open_file_cache`, `keepalive_timeout 30`, `/_files/` & `/_konten/` internal dengan header seperti dev.conf, buffer fastcgi.
- Redis: `maxmemory 1gb`, `noeviction` untuk DB antrean/meta (antrean tidak boleh tergusur) — ruling bila tetap `volatile-lru`.

- [ ] `nginx -t -c` dengan production.conf (path disesuaikan ke container) → "syntax is ok".
- [ ] PostgreSQL dev dijalankan ulang dengan konfigurasi ini; `SHOW shared_buffers`, `SHOW synchronous_commit` sesuai; `CREATE EXTENSION pg_stat_statements` berhasil.
- [ ] PgBouncer lokal dengan pgbouncer.ini (host disesuaikan); suite PHPUnit jalan lewat port 6432 → hijau. Commit.

### Task 4: Load test penuh, perbaikan bottleneck, `docs/tuning.md`

**Files:**
- Create: `docs/tuning.md`, `loadtest/results/2026-12-07-*.txt` (ringkasan k6 + hasil verify + 10 query teratas pg_stat_statements)
- Modify: kode/konfigurasi sesuai temuan; `README.md` (status Fase 5, bagian Load test)

- [ ] Jalankan stack lokal seperti produksi (nginx + FPM + PgBouncer + PG + Redis + 1 worker), seed 1.700 siswa, `loadtest:prepare`, lalu `k6 run loadtest/exam.js` (VUS=1700, RAMP=180, THINK=20) dengan ringkasan ke file. Catat CPU/memori (vmstat 5).
- [ ] `loadtest:verify` → `missing = wrong = in_progress = 0`, `graded = submitted = exam_submitted`.
- [ ] Bila threshold gagal: urutkan bottleneck dari data (p95 per tag, pg_stat_statements, slow log, CPU). Untuk tiap perbaikan perilaku kode: tes RED → GREEN; untuk konfigurasi: catat nilai lama/baru dan alasan di ledger. Ulangi run penuh sampai lulus atau batasnya terdokumentasi jujur.
- [ ] EXPLAIN (ANALYZE) query panas (autosave UPSERT, `AttemptMeta` fallback, `users` by PK, `course_members` role, `quiz_attempts` openFor, buku nilai) → hasil di tuning.md; index yang kurang ditambahkan lewat migrasi baru dengan tes.
- [ ] `docs/tuning.md`: hasil (angka nyata + catatan bahwa k6 berjalan di mesin yang sama), konfigurasi per komponen dan alasannya, cara mengulang load test, batas ukuran (kapan menambah server), catatan NAT sekolah (`LOGIN_MAX_PER_IP`), catatan pemantauan saat ujian.
- [ ] README: Fase 5 ✅, bagian Load test singkat merujuk `loadtest/README.md` dan `docs/tuning.md`. Suite hijau → commit, push.
