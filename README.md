# LMS Sekolah

LMS ringan untuk sekolah: kelas, materi, dan kuis yang kompatibel dengan Moodle XML. Dirancang untuk melayani **1.700 siswa yang ujian bersamaan** di satu server 4 vCPU / 8 GB.

- **Stack:** PHP 8.3 (Slim 4) · PostgreSQL 16 + PgBouncer · Redis 7 · Nginx + PHP-FPM · Twig + htmx (tanpa build step)
- **Dokumen desain:** [`docs/superpowers/specs/2026-12-06-lms-design.md`](docs/superpowers/specs/2026-12-06-lms-design.md)

## Status fase

| Fase | Isi | Status |
|---|---|---|
| 1 | Auth, peran, pengguna, rombel, kelas, enrol, impor CSV, seeder | ✅ selesai |
| 2 | Materi (HTML/ZIP, PPT, DOC, PDF) | ⏳ |
| 3 | Bank soal + impor/ekspor Moodle XML | ⏳ |
| 4 | Kuis, attempt, autosave, penilaian, gradebook | ⏳ |
| 5 | Optimasi + load test 1.700 pengguna | ⏳ |
| 6 | Hardening keamanan + dokumentasi lengkap | ⏳ |

## Konsep

- **Pengguna** punya satu peran: `admin`, `teacher` (guru), atau `student` (siswa).
- **Rombel** = rombongan belajar (mis. "XI IPA 2").
- **Kelas** = mata pelajaran per rombel (mis. "Matematika XI IPA 2"), setara *course* di Moodle. Kelas berisi topik/pertemuan, dan topik berisi materi serta kuis.
- Menghubungkan rombel ke kelas meng-enrol semua anggota rombel secara otomatis. Siswa yang ditambahkan ke rombel kemudian ikut ter-enrol, dan yang dikeluarkan ikut dilepas.

## Instalasi lokal (Docker)

```bash
cp .env.example .env
docker compose up -d --build
docker compose exec app php bin/console migrate
docker compose exec app php bin/console seed          # data contoh: 1.700 siswa
```

Buka http://localhost:8080.

| Akun contoh | Password |
|---|---|
| `admin` | `admin12345` (wajib diganti saat pertama masuk) |
| `guru1` … `guru5` | `guru12345` |
| `siswa0001` … `siswa1700` | `siswa123` |

Layanan di `docker-compose.yml`: `nginx` (port 8080), `app` (PHP-FPM), `worker` (job background + LibreOffice), `postgres`, `pgbouncer` (mode transaction), dan `redis`.

## Instalasi lokal tanpa Docker

Kebutuhan: PHP 8.3 dengan ekstensi `pdo_pgsql redis intl zip mbstring fileinfo xmlreader opcache`, Composer, PostgreSQL 16, dan Redis ≥ 6.2.

```bash
composer install
cp .env.example .env               # sesuaikan DB_* dan REDIS_*
createdb lms && createdb lms_test
php bin/console migrate
php bin/console seed
php -S localhost:8000 -t public    # server pengembangan
php bin/console worker             # di terminal lain
```

## Perintah konsol

| Perintah | Fungsi |
|---|---|
| `bin/console migrate` | Menerapkan migrasi di `migrations/*.sql` (idempoten) |
| `bin/console seed [--siswa=1700]` | Mengisi data contoh (idempoten) |
| `bin/console worker [--max-jobs=1000]` | Menjalankan worker background. Worker berhenti sendiri setelah N job agar memori bersih, jadi jalankan di bawah supervisor/systemd |
| `bin/console queue:stats` | Menampilkan isi antrean (ready, processing, delayed, dead) |

## Konfigurasi `.env`

| Variabel | Default | Keterangan |
|---|---|---|
| `APP_ENV` | `local` | `production` di server |
| `APP_DEBUG` | `true` | **Wajib `false` di produksi** (detail error disembunyikan, cache Twig/DI aktif) |
| `APP_KEY` | – | Kunci rahasia acak 32+ karakter: `php -r "echo bin2hex(random_bytes(32));"` |
| `APP_TIMEZONE` | `Asia/Jakarta` | Zona waktu tampilan |
| `DB_HOST`, `DB_PORT` | `127.0.0.1`, `5432` | Di produksi arahkan ke PgBouncer (port 6432) |
| `DB_DATABASE`, `DB_DATABASE_TEST` | `lms`, `lms_test` | Database aplikasi dan database tes |
| `DB_USERNAME`, `DB_PASSWORD` | `lms` | |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB` | `127.0.0.1`, `6379`, –, `0` | Untuk session, cache, rate limit, antrean |
| `REDIS_DB_TEST` | `15` | Database Redis untuk tes (dikosongkan setiap tes) |
| `SESSION_LIFETIME` | `28800` | Detik (8 jam) |
| `SESSION_SECURE_COOKIE` | `false` | **`true` di produksi (HTTPS)** |
| `TRUSTED_PROXIES` | – | IP/CIDR load balancer, dipisah koma, agar IP asli siswa terbaca dari `X-Forwarded-For` |
| `LOGIN_MAX_PER_USERNAME` | `5` | Gagal login per username per 5 menit sebelum diblokir sementara |
| `LOGIN_MAX_PER_IP` | `300` | Gagal login per IP per 5 menit. Sengaja tinggi karena seluruh siswa sering berbagi satu IP publik (NAT Wi-Fi sekolah) |
| `ARGON_MEMORY_KIB`, `ARGON_TIME` | `19456`, `2` | Parameter hash password argon2id |
| `STORAGE_PATH` | `storage/app` | Lokasi file unggahan (di luar web root) |
| `UPLOAD_MAX_MB` | `50` | Batas ukuran unggahan |

## Impor pengguna (CSV)

Menu **Admin → Impor**. Format kolom:

```
nama,username,email,password,peran,kelas,rombel
Siti Aminah,siti.aminah,siti@sekolah.sch.id,Awal12345,siswa,,X-IPA-1
Budi Santoso,budi.guru,,Guru12345,guru,"MTK-X-IPA-1;MTK-X-IPA-2",
```

- File dari Excel didukung: pemisah `;` atau `,`, BOM UTF-8, maupun encoding Windows-1252.
- `peran`: `siswa`, `guru`, atau `admin`. Kolom `kelas` dan `rombel` berisi kode, boleh lebih dari satu dipisah `;`. Guru di-enrol sebagai pengajar.
- Username yang sudah ada akan diperbarui. Password hanya diubah jika kolomnya diisi.
- Impor diproses worker di latar belakang. Baris yang gagal ditampilkan beserta alasannya dan bisa diunduh sebagai CSV, tanpa membatalkan baris lain.

## Tes otomatis

```bash
vendor/bin/phpunit
```

Tes integrasi memakai database `DB_DATABASE_TEST` (skema dibuat ulang setiap run) dan Redis DB `REDIS_DB_TEST`.

## Backup & restore

```bash
# Backup harian (format custom, terkompresi)
pg_dump -h 127.0.0.1 -U lms -Fc lms > backup/lms-$(date +%F).dump
# File unggahan
tar czf backup/storage-$(date +%F).tgz storage/app

# Restore
createdb lms_restore
pg_restore -h 127.0.0.1 -U lms -d lms_restore --no-owner backup/lms-2026-12-06.dump
```

- `pg_dump` dijalankan langsung ke PostgreSQL (port 5432), bukan lewat PgBouncer.
- Redis berisi session dan antrean (AOF aktif). Data ini tidak wajib di-backup: jika hilang, pengguna cukup login ulang. Jawaban kuis selalu tersimpan di PostgreSQL.
- Contoh cron (pukul 02.00, simpan 14 hari): `0 2 * * * pg_dump -Fc lms > /backup/lms-$(date +\%F).dump && find /backup -name 'lms-*.dump' -mtime +14 -delete`

## Produksi (ringkas)

Panduan lengkap beserta tuning PHP-FPM, Nginx, PostgreSQL, dan Redis untuk 1.700 pengguna akan ada di `docs/tuning.md` (Fase 5). Pokok-pokoknya:

1. `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, dan `APP_KEY` acak.
2. `composer install --no-dev --classmap-authoritative`
3. Nginx dengan HTTPS, gzip, dan cache aset panjang (lihat `deploy/nginx/`). Lokasi `/_files/` harus `internal`.
4. PHP-FPM + OPcache (`deploy/php/`). Aplikasi menyambung ke PgBouncer (`deploy/pgbouncer/`).
5. `bin/console worker` dijalankan oleh systemd/supervisor (selalu restart).
6. `bin/console migrate` setiap kali deploy.

## Struktur folder

```
app/          kode PHP (namespace App\)
  Console/    perintah CLI
  Domain/     logika bisnis per modul (User, Course, Job, ...)
  Http/       controller, middleware, session, view
  Infra/      Db, Redis, Queue, RateLimiter, Audit, Config
  Jobs/       handler job background
  Worker/     worker antrean
bin/console   entrypoint CLI
config/       container, middleware, routes, jobs
migrations/   skema database (SQL)
public/       web root (index.php, assets)
templates/    template Twig
tests/        PHPUnit (Unit, Integration, fixtures)
deploy/       konfigurasi nginx, php, pgbouncer, redis
docs/         desain & rencana
```
