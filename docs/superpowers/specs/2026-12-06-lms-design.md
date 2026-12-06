# Desain LMS Ringan dengan Kuis Kompatibel Moodle

Tanggal: 2026-12-06 · Status: **disetujui**

## 1. Tujuan dan alasan

LMS untuk satu sekolah yang ringan, cepat, dan mudah dirawat. Fitur intinya: manajemen kelas, materi (HTML/PPT/DOC/PDF), dan kuis setara Moodle yang bisa impor/ekspor Moodle XML. Sistem harus sanggup melayani **1.700 siswa yang ujian bersamaan** di satu server 4 vCPU / 8 GB, dengan p95 < 500 ms, error < 0,5%, dan **tanpa ada jawaban yang hilang**.

### Bukan tujuan (v1)
- Login SSO (akun belajar.id/Google). Akun dibuat manual atau lewat CSV.
- Multi-tenant (satu instalasi = satu sekolah).
- Mode kuis interaktif/immediate feedback. v1 hanya **deferred feedback** (mode ujian).
- Safe Exam Browser / Exambro.
- Subdomain konten terpisah (sekolah tidak punya). Konten HTML disajikan dari path terpisah.

### Anti-tujuan (dianggap gagal walau "jalan")
- Jawaban siswa hilang karena koneksi putus atau server sibuk.
- Konten HTML unggahan guru bisa membaca sesi/cookie LMS.
- Siswa bisa melihat attempt/kelas milik orang lain.

## 2. Keputusan dari pemilik proyek
| Topik | Keputusan |
|---|---|
| Arti "kelas" | Mata pelajaran per rombel (setara course Moodle). Ada entitas **rombel** untuk enrol massal. |
| Akun | Manual atau CSV saja. Tanpa SSO. |
| Autosave | Ditulis **langsung ke PostgreSQL** dengan satu UPSERT idempoten. Buffer Redis hanya jika load test membuktikan perlu. |
| Mode kuis | Deferred feedback saja. |
| Keamanan ujian | **Deteksi pindah tab**. Ditambah kata sandi kuis dan batas IP (paritas Moodle, murah). |
| Domain konten | Tidak ada subdomain. Pakai path `/konten/…` + sandbox. |

## 3. Pendekatan yang dipertimbangkan
1. **PHP 8.3 + Slim 4** (dipilih). Bootstrap per request kecil, tanpa magic, cocok dengan PHP-FPM + OPcache. Perkiraan beban puncak sekitar 100 req/s, jauh di bawah kapasitas PHP-FPM di 4 vCPU.
2. Laravel + Octane/tuning. Lebih banyak fitur bawaan, tetapi overhead per request lebih besar dan lebih banyak yang harus di-tuning.
3. Go. Lebih cepat per request, tetapi biaya perawatan untuk sekolah lebih tinggi, dan bottleneck sebenarnya ada di desain autosave/cache, bukan bahasa.

## 4. Stack
- PHP 8.3, Slim 4, PHP-DI, Twig (auto-escape), PDO murni (prepared statements), migrasi berupa file SQL dengan runner sendiri.
- HTML Purifier (sanitasi teks soal), Flysystem v3 (lokal / S3), OpenSpout (CSV/XLSX streaming), PHPUnit.
- PostgreSQL 16 + PgBouncer (transaction pooling), Redis 7 (session, cache, rate limit, antrean, ZSET deadline).
- Nginx (gzip, cache header panjang, X-Accel-Redirect) + PHP-FPM.
- Frontend: Twig SSR + htmx + Alpine.js + SortableJS + PDF.js prebuilt, dengan CSS sendiri. Tanpa build step. Mobile-first, bahasa Indonesia.
- Zona waktu default Asia/Jakarta (bisa diubah).

## 5. Arsitektur
```
Browser ─HTTPS─> Nginx ──> PHP-FPM (Slim, stateless, N instance) ──> PgBouncer ──> PostgreSQL
                  │  /konten/{token}/…  (materi HTML, CSP sandbox)        ▲
                  │  /_files/ internal  (X-Accel-Redirect)                │
                  └──────────────> Redis <──── Worker (bin/worker) ───────┘
```
- **Stateless:** session ada di Redis (phpredis handler), file ada di storage bersama/S3, sehingga instance aplikasi bisa ditambah di belakang load balancer.
- **Worker:** impor CSV/XML, konversi LibreOffice→PDF, finalisasi attempt, rekap nilai. Scheduler internal di worker memindai ZSET deadline tiap 5 detik dan menyapu DB tiap 60 detik.
- **Antrean:** reliable queue di Redis (LMOVE ke list "processing", retry dengan backoff, dead-letter).

### 5.1 Alur kuis
1. **Mulai attempt:** layout dibuat sekali (slot → question_version_id, maxmark, urutan jawaban hasil acak, page), lalu disimpan di `quiz_attempts.layout`. Deadline = `min(started + time_limit, time_close)`. Metadata attempt (owner, deadline, status) disimpan di Redis `attempt:{id}`, deadline masuk ZSET `attempts:deadlines`.
2. **Konten kuis:** snapshot render soal (HTML sudah disanitasi, tanpa kunci jawaban) di Redis `quiz:{id}:v{version}:q:{versionId}`. Versi kuis naik setiap ada perubahan.
3. **Autosave klien:** state jawaban dicadangkan di localStorage. Hanya slot yang berubah yang dikirim (debounce 30 detik, saat pindah halaman, dan `pagehide` via `fetch keepalive`), dengan nomor `seq` per slot yang selalu naik. Jika gagal, klien mencoba ulang dengan backoff dan menampilkan indikator "tersimpan / belum tersimpan".
4. **Autosave server:** session dibaca lalu `session_write_close()`. Meta attempt dibaca dari Redis (fallback ke DB). Validasi deadline + grace 15 detik. Lalu satu query:
   `INSERT INTO attempt_answers … ON CONFLICT (attempt_id, slot) DO UPDATE SET … WHERE attempt_answers.seq < EXCLUDED.seq`.
   Respons berisi sisa detik menurut server.
5. **Submit / waktu habis:** status diubah menjadi `submitted`, lalu job `GradeAttempt` masuk antrean. Worker menilai soal objektif dan memperbarui `quiz_grades` sesuai metode penilaian. Essay ditandai `needs_grading`.
6. **Deteksi pindah tab:** event `visibilitychange`/`blur` dikirim (di-batch bersama autosave) ke `attempt_events`. Pengaturan per kuis: `off` / `catat` / `catat + peringatan` / `submit otomatis setelah N kali`. Guru melihat jumlah dan waktu pelanggaran di halaman penilaian.

### 5.2 Materi HTML tanpa subdomain
- Disajikan di `/konten/{token}/{path}`. `token` adalah HMAC(material_id, kedaluwarsa), sehingga autentikasi memakai token, bukan cookie. Aset relatif tetap berfungsi.
- `<iframe sandbox="allow-scripts allow-forms allow-popups">` **tanpa** `allow-same-origin`, sehingga dokumen mendapat origin opaque. `document.cookie` dan storage LMS tidak bisa diakses.
- Respons `/konten/` juga membawa header `Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups`, sehingga konten tetap ter-sandbox walau dibuka langsung di tab baru.
- Cookie session: `HttpOnly; Secure; SameSite=Lax`. Request dari origin opaque dihitung cross-site, jadi cookie tidak terkirim. POST LMS juga wajib CSRF token.
- Ekstraksi ZIP: path dinormalisasi; entri absolut, `..`, symlink, dan nama berbahaya ditolak; batas jumlah entri dan total ukuran hasil ekstrak (anti zip-bomb). Wajib ada `index.html` (di root atau satu folder di bawahnya).

### 5.3 File lain
Validasi MIME asli dengan `finfo` (plus pemeriksaan struktur ZIP untuk OOXML). Batas ukuran bisa diatur. File disimpan dengan nama acak di luar web root. Unduhan dicek haknya oleh PHP, lalu dialirkan oleh Nginx via `X-Accel-Redirect` (lokal) atau redirect ke presigned URL (S3). Konversi PPT/DOC→PDF memakai LibreOffice headless di worker (dengan timeout). Pratinjau memakai PDF.js agar bisa dibuka di HP.

## 6. Skema database
```
users ─┬─< course_members >── courses ──< sections ──< course_items (material|quiz, position)
       ├─< cohort_members >── cohorts (rombel) ──< course_cohorts (sinkron enrol)
       │                         courses ──< materials ──> files
       │                         courses ──< question_categories (parent_id)
       │                                       └──< questions ──< question_versions ──< question_files ──> files
       │                         courses ──< quizzes ──< quiz_slots
       │                                       └──< quiz_attempts ──< attempt_answers
       │                                                        └──< attempt_events
       ├─< quiz_grades, jobs, audit_logs
settings (key/value)
```
Tabel utama:
- `users(id, username UNIQUE, email, name, password_hash, role{admin,teacher,student}, is_active, must_change_password, last_login_at, timestamps)`
- `cohorts(id, code UNIQUE, name, academic_year)` = rombel, `cohort_members(cohort_id, user_id)`
- `courses(id, code UNIQUE, name, description, academic_year, archived_at)`
- `course_members(course_id, user_id, role{teacher,student}, source{manual,csv,cohort}) PK(course_id,user_id)`, index `(user_id)`
- `course_cohorts(course_id, cohort_id)`: enrol seluruh rombel; anggota rombel di-enrol dengan `source=cohort`.
- `sections(id, course_id, title, summary, position)`, `course_items(id, course_id, section_id, kind, material_id|quiz_id, position, visible)`
- `files(id, storage_key, sha256, mime, size, original_name, created_by)`
- `materials(id, course_id, kind{html,document}, title, description, file_id, preview_file_id, html_root, conversion_status)`
- `question_categories(id, course_id, parent_id, name, info, sort)`
- `questions(id, category_id, current_version_id, hidden, created_by)`; `question_versions(id, question_id, version, qtype, name, questiontext, questiontextformat, generalfeedback, defaultgrade numeric(12,7), penalty numeric(12,7), data jsonb, idnumber)`; `question_files(question_version_id, file_id, filearea, filename)`
- `quizzes(id, course_id, title, intro, time_open, time_close, time_limit_sec, attempts_allowed, grade_method{highest,average,first,last}, shuffle_questions, shuffle_answers, questions_per_page, review_options jsonb, max_grade, password_hash, ip_subnets, tab_policy, tab_limit, version)`
- `quiz_slots(id, quiz_id, position, page, maxmark, question_id NULL, random_category_id NULL, random_include_sub, random_count)`
- `quiz_attempts(id, quiz_id, user_id, attempt_no, status{in_progress,submitted,graded}, started_at, deadline_at, submitted_at, layout jsonb, sumgrades, needs_grading, tab_violations)` UNIQUE `(quiz_id,user_id,attempt_no)`, partial index `(deadline_at) WHERE status='in_progress'`
- `attempt_answers(attempt_id, slot, response jsonb, seq, saved_at, fraction, mark, comment, graded_by, graded_at) PK(attempt_id,slot)`
- `attempt_events(id, attempt_id, kind, occurred_at, data)`
- `quiz_grades(quiz_id, user_id, grade, updated_at) PK`
- `jobs(id, type, status, created_by, payload jsonb, progress, report jsonb, timestamps)`
- `audit_logs(id, user_id, action, entity_type, entity_id, data jsonb, ip, created_at)`

## 7. Penilaian (semantik Moodle, deferred feedback)
- **multichoice tunggal:** fraction jawaban yang dipilih (boleh negatif).
- **multichoice banyak jawaban:** jumlah fraction yang dipilih, dijepit ke [0, 1].
- **truefalse:** fraction jawaban yang dipilih.
- **shortanswer:** jawaban pertama yang cocok (wildcard `*`, `usecase`), memakai fraction terbesar di antara yang cocok.
- **numerical:** |x − jawaban| ≤ toleransi, memakai fraction terbesar yang cocok.
- **matching:** benar / jumlah subquestion.
- **cloze:** Σ(bobot_i × fraction_i) / Σ bobot_i.
- **essay:** manual. **description:** tanpa nilai.
- Nilai soal = fraction × maxmark. Penalty disimpan dan diekspor, tetapi tidak dipakai (deferred feedback, sama seperti Moodle).
- Total attempt dijepit minimal 0, lalu diskalakan ke `max_grade`.
- Statistik soal: indeks kesukaran (% benar) dan daya beda D = PA − PB (kelompok atas/bawah 27%).

## 8. Moodle XML
XMLReader streaming per `<question>`. Setiap node diparse dengan DOM yang dibuat dengan `LIBXML_NONET` dan tanpa `LIBXML_NOENT`/DTDLOAD; dokumen yang berisi DOCTYPE ditolak (anti XXE/billion laughs). Didukung: category (`$course$/A/B`, `$system$`, `$module$`, `$cat1$`), multichoice, truefalse, shortanswer, numerical, matching, essay, description, cloze. Gambar `<file encoding="base64">` + `@@PLUGINFILE@@`. Tipe lain dilewati dengan alasan. Hasilnya berupa laporan berhasil/dilewati per soal. Ekspor menghasilkan XML yang setara, dan round-trip impor → ekspor → impor dites.

## 9. Keamanan
CSRF token di semua POST (termasuk htmx via header). Otorisasi per peran dan per kelas di middleware + policy. Prepared statements, Twig auto-escape, HTML Purifier untuk HTML soal/materi inline. Header keamanan: CSP ketat untuk halaman LMS, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`, `X-Content-Type-Options`. Rate limit login per username+IP dan per IP. Password argon2id dengan parameter terkalibrasi. Audit log untuk perubahan nilai, hapus kelas, impor, dan reset password.

## 10. Performa
Target: 1.700 VU, p95 < 500 ms, error < 0,5%. Strateginya: session Redis tanpa lock lama; cache snapshot kuis; autosave satu query; submit asinkron; PgBouncer; index dicek dengan EXPLAIN; aset statis dengan `Cache-Control: immutable` + gzip; halaman siswa < 100 KB. Dibuktikan dengan k6 (`loadtest/`) dan dokumen tuning (`docs/tuning.md`).

## 11. Fase
1. Auth, peran, pengguna, rombel, kelas, enrol, impor CSV, seeder.
2. Materi (HTML/ZIP, PPT, DOC, PDF).
3. Bank soal + impor/ekspor Moodle XML.
4. Kuis, attempt, autosave, deteksi pindah tab, penilaian, gradebook, statistik.
5. Optimasi + load test 1.700 VU.
6. Hardening keamanan + dokumentasi.

## 12. Diserahkan ke pembangun (keputusan saya)
- Antrean Redis buatan sendiri, bukan framework antrean.
- Satu server sebagai baseline tuning, dengan catatan untuk server app/DB yang dipisah.
- Teks UI bahasa Indonesia langsung di template; kode berbahasa Inggris.
- Format CSV pengguna: `nama,username,email,password,peran,kelas,rombel`. `kelas` dan `rombel` boleh berisi banyak kode dipisah `;`.
