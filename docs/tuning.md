# Tuning & hasil load test (1.700 siswa, 4 vCPU / 8 GB)

Dokumen ini menjelaskan konfigurasi produksi di folder `deploy/`, alasannya, hasil load test, dan cara mengulanginya di server sekolah.

## 1. Hasil load test (2026-12-07)

Data lengkap: [`loadtest/results/2026-12-07-1700vu.txt`](../loadtest/results/2026-12-07-1700vu.txt).

**Skenario.** 1.700 siswa virtual masuk selama 180 detik, lalu mengerjakan ujian 30 soal (18 PG, 4 benar/salah, 4 isian singkat, 2 numerik, 2 esai) dengan 5 soal per halaman, urutan soal diacak, dan jeda berpikir sekitar 20 detik. Langkah tiap siswa: login (5% salah sandi lebih dulu) → beranda → kelas → kuis → mulai → 6 halaman, masing-masing dengan autosave draf JSON lalu simpan form → ringkasan → kirim → tinjau. Tiap siswa menjawab dengan jawaban yang dapat dihitung dari nama pengguna dan nomor soal, sehingga `loadtest:verify` bisa memeriksa bahwa setiap jawaban final benar-benar tersimpan.

**Stack.** nginx 1.24, PHP-FPM 8.3 (`pm static` 32, OPcache produksi), PgBouncer 1.22 (mode transaction, pool 20), PostgreSQL 16, Redis 7, dan 1 worker. `APP_ENV=production`, dengan berkas konfigurasi persis dari `deploy/`.

| Metrik | Target | Hasil |
|---|---|---|
| p95 seluruh permintaan | < 500 ms | **113,5 ms** (p50 34, p90 87,4, p99 179,2) |
| Tingkat error | < 0,5% | **0%** (45.985 permintaan, 98,4 req/dtk) |
| Ujian terkirim | 1.700 | **1.700** |
| Jawaban hilang / salah (`loadtest:verify`) | 0 | **0 / 0** dari 51.000 |

p95 per langkah: login 171 ms, mulai ujian 186 ms, halaman soal 113 ms, autosave 105 ms, simpan halaman 117 ms, kirim 72 ms.

**Sumber daya selama run.**

| Komponen | Pemakaian |
|---|---|
| CPU | rata-rata 42% (us+sy), puncak 77%; tanpa swap |
| PHP-FPM (33 proses) | ± 1,6 GB RSS, rata-rata 48 MB per proses |
| PostgreSQL | ± 1,1 GB RSS |
| Redis | 7,3 MB pada puncak |
| PgBouncer | puncak 601 transaksi/dtk; tunggu pool rata-rata per menit paling lama 7 ms |

Semua query panas rata-rata di bawah 0,35 ms (lihat bagian 3).

**Catatan kejujuran.**

- Generator beban berjalan di **mesin yang sama** dengan server, sehingga sebagian CPU di atas dipakai generator. Di server sungguhan bebannya lebih ringan, tetapi ada latensi jaringan sekolah yang tidak terukur di sini.
- Pengukuran memakai runner Node (`loadtest/run-node.mjs`) karena k6 tidak bisa dipasang di lingkungan pengembangan ini. Skenario k6 `loadtest/exam.js` memakai logika jawaban dan parsing yang sama (`loadtest/lib.js`), tetapi baru diperiksa sintaksnya. **Jalankan k6 dari mesin terpisah sebelum ujian pertama** (bagian 4).
- Mesin uji punya RAM 16 GB, sedangkan konfigurasi disetel untuk 8 GB. Total pemakaian yang terukur (± 3 GB untuk PHP, PostgreSQL, dan Redis, ditambah shared buffers yang terisi bertahap) masih muat dalam 8 GB.
- Autosave langsung ke PostgreSQL sudah cukup cepat (UPSERT 0,14 ms rata-rata), jadi buffer Redis untuk jawaban **tidak** dibuat. Jawaban selalu tahan lama sejak permintaan pertama.

## 2. Konfigurasi per komponen

### Nginx — `deploy/nginx/production.conf`

- `listen 443 ssl http2`: nginx 1.24 (Ubuntu 24.04) belum mengenal `http2 on`. Mulai nginx ≥ 1.25.1 sintaks lama ini hanya menghasilkan peringatan deprecated.
- `gzip` untuk HTML, CSS, JS, dan JSON. Halaman siswa (HTML + aset, setelah gzip) berukuran 21–27 KB, jauh di bawah anggaran 100 KB. `tests/Integration/PageBudgetTest.php` menjaga anggaran ini.
- `/assets/` memakai `Cache-Control: public, max-age=31536000, immutable`. URL aset membawa versi, jadi browser siswa cukup mengunduhnya sekali.
- `open_file_cache` untuk aset statis, dan `fastcgi_buffers` cukup besar agar halaman soal tidak ditulis ke disk.
- Server port 80 hanya mengalihkan ke HTTPS, kecuali `/.well-known/acme-challenge/` untuk perpanjangan Let's Encrypt (`certbot certonly --webroot -w /var/www/letsencrypt -d lms.sekolah.sch.id`). Tanpa pengecualian ini, perpanjangan otomatis gagal dan sertifikat kedaluwarsa setelah 90 hari.
- **Tanpa** keepalive ke PHP-FPM: koneksi FastCGI yang idle mengikat worker FPM.
- `/_files/` dan `/_konten/` bersifat `internal` (hanya lewat `X-Accel-Redirect`), dan header CSP diteruskan sesuai README.

### PHP-FPM — `deploy/php/www.conf`, `php.ini`, `production.ini`

- `pm = static`, `pm.max_children = 32`. Dengan rata-rata 48 MB per proses, 32 × ~50 MB ≈ 1,6 GB. Selama run hanya sampai 42 permintaan bersamaan yang tercatat (diukur di sisi klien), sehingga 32 worker dengan backlog 4096 masih longgar. Mode static menghindari biaya `fork` saat lonjakan login.
- `pm.max_requests = 2000` untuk mendaur ulang proses (mencegah kebocoran memori), `request_terminate_timeout = 120s`, dan slowlog di atas 2 detik.
- `production.ini`: OPcache `validate_timestamps=0`. PHP tidak memeriksa perubahan file, jadi **setiap deploy wajib** `rm -rf storage/cache/di` dan `systemctl reload php8.3-fpm`.
- Container PHP-DI dikompilasi ke `storage/cache/di` saat `APP_DEBUG=false` (tes `KernelCompiledTest`).

### PostgreSQL — `deploy/postgres/postgresql.conf`

| Setelan | Nilai | Alasan |
|---|---|---|
| `shared_buffers` | 2GB | ± 25% RAM; seluruh data ujian muat di memori |
| `effective_cache_size` | 4GB | perkiraan cache OS untuk perencana query |
| `work_mem` | 8MB | sort buku nilai 1.700 baris tetap di memori, tetapi aman dikalikan 60 koneksi |
| `max_connections` | 100 | yang menyambung hanya PgBouncer (maks 60) ditambah admin/backup |
| `synchronous_commit` | on | jawaban yang dibalas "tersimpan" benar-benar sudah ada di disk |
| `pg_stat_statements` | aktif | untuk analisis query (bagian 3) |
| `log_min_duration_statement` | 200ms | query lambat tercatat di log |

Autovacuum dibuat lebih agresif untuk `attempt_answers`, yang sangat sering di-UPSERT.

`CREATE EXTENSION pg_stat_statements` harus dijalankan oleh superuser (`sudo -u postgres psql lms -c 'CREATE EXTENSION pg_stat_statements'`), setelah `shared_preload_libraries` diaktifkan dan PostgreSQL di-restart.

### PgBouncer — `deploy/pgbouncer/pgbouncer.ini`

- `pool_mode = transaction`, `default_pool_size = 20`, `max_db_connections = 60`, `max_client_conn = 2000`.
- Selama load test, tunggu pool rata-rata per menit paling lama 7 ms. Jadi pool 20 cukup dan **tidak diubah**.
- `query_wait_timeout = 30`: permintaan yang menunggu koneksi lebih dari 30 detik gagal dengan jelas, bukan menggantung.
- Aplikasi tidak memakai prepared statement di sisi server, sehingga aman dengan mode transaction.

### Redis — `deploy/redis/redis.conf`

- `maxmemory 1gb`, `maxmemory-policy volatile-lru`, AOF aktif. Hanya kunci ber-TTL (session, cache, meta attempt) yang bisa tergusur. Antrean dan jadwal deadline tidak ber-TTL, jadi tidak pernah tergusur.
- Pemakaian nyata 7 MB untuk 1.700 siswa, sehingga batas 1 GB sangat longgar.
- Autosave melepas lock session sebelum menyimpan ke database. Halaman berikutnya dari siswa yang sama tidak menunggu UPSERT selesai.

## 3. Query panas dan indeks

Diukur dengan `pg_stat_statements` selama run dan `EXPLAIN (ANALYZE, BUFFERS)` setelahnya (1.700 attempt, 51.000 jawaban).

| Query | Panggilan | Rata-rata | Rencana |
|---|---|---|---|
| UPSERT draf autosave (`attempt_answers`) | 20.400 | 0,14 ms | arbiter `attempt_answers_pkey`, `ON CONFLICT … WHERE seq < excluded.seq` |
| `quiz_attempts` by PK (fallback meta) | 28.900 | 0,07 ms | Index Scan `quiz_attempts_pkey` |
| `users` by PK (middleware auth) | 42.500 | 0,03 ms | Index Scan `users_pkey` |
| UPSERT jawaban final + nilai | 47.600 | 0,02 ms | arbiter `attempt_answers_pkey` |
| Jawaban satu attempt | 15.300 | 0,06 ms | Index Scan `attempt_answers_pkey` (30 baris) |
| Kuis + item kelas | 25.500 | 0,03 ms | Index Scan |
| Peran di kelas (`course_members`) | — | 0,02 ms | Index Scan `course_members_pkey` |
| Attempt terbuka (`openFor`) | — | 0,02 ms | Index Scan `quiz_attempts_user_idx` |
| Hasil kuis guru (1.700 baris, 50 per halaman) | — | 2,9 ms | Seq Scan + top-N sort; wajar karena hampir semua baris tabel memang diambil |
| Buku nilai kelas 1.700 siswa | — | 1,5 ms | Hash Join; `course_members_course_role_idx` |

Tidak ada indeks yang kurang, jadi tidak ada migrasi baru. Seq Scan hanya muncul pada query yang memang mengambil hampir seluruh tabel. Ulangi pemeriksaan ini bila tabel `quiz_attempts` sudah berisi data beberapa semester: hasil kuis guru akan beralih ke indeks `quiz_attempts_quiz_id_user_id_attempt_no_key` dengan sendirinya.

## 4. Mengulang load test

Jalankan di server staging yang sama spesifikasinya, **jangan di server produksi saat ada siswa**. `loadtest:prepare` menghapus attempt lama kuis uji.

```bash
# Di server: data siswa dan kuis uji
bin/console seed --siswa=1700          # sekali saja; siswa0001..siswa1700, sandi sesuai seeder
bin/console loadtest:prepare           # mencetak {"course_id":..,"quiz_id":..}

# Dari MESIN LAIN (laptop atau VM di jaringan yang sama), dengan k6 terpasang:
BASE_URL=https://lms.sekolah.sch.id COURSE_ID=<id> QUIZ_ID=<id> \
  VUS=1700 RAMP=180 THINK=20 k6 run loadtest/exam.js --summary-export=hasil.json

# Alternatif tanpa k6 (Node 18+):
BASE_URL=... COURSE_ID=<id> QUIZ_ID=<id> VUS=1700 RAMP=180 THINK=20 OUT=hasil.json node loadtest/run-node.mjs

# Kembali di server: pastikan tidak ada jawaban yang hilang
bin/console loadtest:verify --kuis=<id>   # exit 0 = LULUS
```

Selama run, catat `vmstat 5`, log PgBouncer (`LOG stats` tiap menit), dan `SELECT … FROM pg_stat_statements ORDER BY total_exec_time DESC LIMIT 10`. Detail skenario ada di [`loadtest/README.md`](../loadtest/README.md).

Bila run dari mesin terpisah ditujukan ke satu IP, naikkan sementara `LOGIN_MAX_PER_IP` di server uji. Lima persen siswa virtual sengaja salah sandi (85 kegagalan dalam 5 menit), dan angka itu masih di bawah 300.

## 5. Batas ukuran: kapan menambah server

Dengan CPU rata-rata 42% (termasuk generator) dan p95 113 ms, satu server 4 vCPU / 8 GB masih punya ruang untuk 1.700 siswa serentak. Pertimbangkan menambah kapasitas bila salah satu hal berikut terjadi saat ujian:

- **CPU di atas 80% terus-menerus**, atau p95 halaman soal di atas 300 ms. Langkah pertama: naikkan ke 8 vCPU dan `pm.max_children` ke 48–64 (RAM ± 50 MB per proses). Langkah kedua: pisahkan PostgreSQL ke server sendiri.
- **Peserta serentak di atas ± 3.000**: tambah server aplikasi kedua di belakang load balancer. Aplikasi tidak menyimpan state di disk lokal kecuali `storage/` (unggahan), jadi `storage/app` perlu dipindah ke penyimpanan bersama (NFS). Isi `TRUSTED_PROXIES` dengan IP load balancer.
- **Tunggu pool PgBouncer di atas 50 ms** (`LOG stats … wait`): naikkan `default_pool_size` ke 30. Pastikan tetap `≤ max_db_connections` dan bahwa PostgreSQL tidak kehabisan CPU.
- **Redis di atas 500 MB**: tidak diharapkan (7 MB untuk 1.700 siswa). Periksa antrean yang menumpuk dengan `bin/console queue:stats`.

## 6. NAT sekolah dan batas login

Biasanya semua komputer lab keluar lewat **satu IP publik**. Batas login per IP (`LOGIN_MAX_PER_IP`, bawaan 300 per 5 menit) **hanya menghitung login yang gagal**. 1.700 login yang berhasil tidak terkena batas ini, tetapi 300 salah ketik sandi dalam 5 menit dari satu lab akan mengunci lab itu selama sisa jendela.

- Bila sekolah besar memakai satu IP, naikkan menjadi 600–1000 untuk hari ujian. Batas per nama pengguna (`LOGIN_MAX_PER_USERNAME=5`) tetap melindungi tiap akun dari tebak sandi.
- Bila LMS berada di belakang reverse proxy atau load balancer, isi `TRUSTED_PROXIES`. Tanpa itu, semua siswa terlihat berasal dari IP proxy.

## 7. Pemantauan saat ujian

Sebelum ujian (H-1):

- `curl -s https://lms.sekolah.sch.id/health` harus mengembalikan `ok` (memeriksa database dan Redis).
- Worker berjalan (systemd/supervisor, mis. `systemctl status lms-worker` bila unit diberi nama itu). Worker menilai attempt dan **mengirim otomatis attempt yang waktunya habis**.
- `bin/console queue:stats` menunjukkan antrean kosong.
- Lakukan uji singkat 50–100 VU dari luar jaringan sekolah.

Selama ujian:

- `vmstat 5`: kolom `us+sy` di bawah 80% dan `si/so` (swap) tetap 0.
- `tail -f /var/log/postgresql/pgbouncer*.log | grep stats`: nilai `wait` di bawah 50 ms.
- Log lambat PHP-FPM (slowlog di atas 2 detik) dan PostgreSQL (`log_min_duration_statement` 200 ms) seharusnya sepi.
- `bin/console queue:stats`: antrean penilaian naik saat siswa mengirim, lalu turun lagi dalam hitungan detik.
- Jangan deploy selama ujian. Reload PHP-FPM memang tidak memutus siswa, tetapi permintaan yang sedang berjalan bisa melambat.

Bila terjadi gangguan, jawaban siswa aman. Setiap autosave dan setiap pindah halaman sudah tersimpan di PostgreSQL. Halaman ujian menyimpan antrean jawaban di browser dan mengirim ulang ketika koneksi pulih. Bila worker sempat mati, attempt yang lewat waktu akan dikirim otomatis begitu worker hidup kembali.

## 8. Langkah deploy

1. `git pull && composer install --no-dev --classmap-authoritative`
2. `bin/console migrate`
3. `rm -rf storage/cache/di` (container PHP-DI terkompilasi)
4. `systemctl reload php8.3-fpm` (OPcache `validate_timestamps=0`)
5. Restart worker (`systemctl restart lms-worker` atau `supervisorctl restart …`, sesuai nama layanan)
6. `curl -s https://…/health`
