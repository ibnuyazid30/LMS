# LMS Sekolah

LMS ringan untuk sekolah: kelas, materi, dan kuis yang kompatibel dengan Moodle XML. Dirancang untuk melayani **1.700 siswa yang ujian bersamaan** di satu server 4 vCPU / 8 GB.

- **Stack:** PHP 8.3 (Slim 4) · PostgreSQL 16 + PgBouncer · Redis 7 · Nginx + PHP-FPM · Twig + htmx (tanpa build step)
- **Dokumen desain:** [`docs/superpowers/specs/2026-12-06-lms-design.md`](docs/superpowers/specs/2026-12-06-lms-design.md)

## Dokumentasi

| Untuk | Dokumen |
|---|---|
| Pengelola server | [Instalasi produksi](docs/instalasi-produksi.md) · [Tuning & load test](docs/tuning.md) · [Keamanan](docs/keamanan.md) |
| Admin sekolah | [Panduan admin](docs/panduan-admin.md) |
| Guru | [Panduan guru](docs/panduan-guru.md) |
| Siswa | [Panduan siswa](docs/panduan-siswa.md) |

## Status fase

| Fase | Isi | Status |
|---|---|---|
| 1 | Auth, peran, pengguna, rombel, kelas, enrol, impor CSV, seeder | ✅ selesai |
| 2 | Materi (HTML/ZIP, PPT, DOC, PDF, paket SCORM) | ✅ selesai |
| 3 | Bank soal + impor/ekspor Moodle XML | ✅ selesai |
| 4 | Kuis, attempt, autosave, penilaian, gradebook, statistik | ✅ selesai |
| 5 | Optimasi + load test 1.700 pengguna | ✅ selesai |
| 6 | Hardening keamanan + dokumentasi lengkap | ✅ selesai |

## Konsep

- **Pengguna** punya satu peran: `admin`, `teacher` (guru), atau `student` (siswa).
- **Rombel** = rombongan belajar (mis. "XI IPA 2").
- **Kelas** = mata pelajaran per rombel (mis. "Matematika XI IPA 2"), setara *course* di Moodle. Kelas berisi topik/pertemuan, dan topik berisi materi serta kuis.
- Menghubungkan rombel ke kelas meng-enrol semua anggota rombel secara otomatis. Siswa yang ditambahkan ke rombel kemudian ikut ter-enrol, dan yang dikeluarkan ikut dilepas.

### Materi

- **Dokumen** (PDF, DOC/DOCX, PPT/PPTX, ODT, ODP): isi file diperiksa (bukan hanya ekstensinya), disimpan dengan nama acak di luar web root, dan diunduh dengan nama aslinya setelah hak akses dicek (Nginx `X-Accel-Redirect`). PDF langsung dipratinjau dengan PDF.js. Dokumen kantor dikonversi ke PDF oleh worker memakai LibreOffice headless. Jika LibreOffice tidak ada, konversi gagal, atau melebihi `OFFICE_TIMEOUT`, halaman menampilkan "Pratinjau tidak tersedia" dan unduhan tetap berjalan.
- **Konten HTML** (satu file `.html` atau `.zip` berisi `index.html`, boleh di dalam satu folder induk): ZIP diperiksa dulu (path traversal, symlink, ekstensi server, ZIP bomb, maksimal 2.000 file atau 200 MB) lalu diekstrak. Konten ditampilkan di iframe `sandbox` tanpa `allow-same-origin` dari path `/konten/...` yang membawa token bertanda tangan (berlaku 6 jam) dan header `Content-Security-Policy: sandbox`, sehingga skrip di dalamnya tidak bisa membaca cookie atau halaman LMS.
- **Paket SCORM** (1.2 dan 2004, `.zip` berisi `imsmanifest.xml`): file pembuka diambil dari SCO pertama di organisasi bawaan, lalu paket diekstrak dengan pemeriksaan yang sama seperti ZIP HTML. Saat diluncurkan, API SCORM (`window.API` / `window.API_1484_11`) beserta data CMI siswa disisipkan ke file pembuka. Data kembali ke LMS lewat `postMessage` ke halaman materi, lalu disimpan ke `scorm_tracks`: status, nilai tertinggi 0–100, lama belajar, posisi, dan `suspend_data`. Guru dan admin selalu dalam mode pratinjau. Guru punya **Laporan** per paket, dan nilai masuk buku nilai. Batasan: paket dengan bingkai bertingkat (Articulate Rise) tampil tetapi tidak mencatat nilai; multi-SCO hanya menjalankan SCO pertama.
- Materi bisa disembunyikan dari siswa dan digeser antar-topik (drag & drop).

### Bank soal

Tombol **Bank soal** di halaman kelas (hanya guru/admin kelas itu). Setiap kelas punya satu kategori teratas ("Default untuk …") dan kategori bertingkat di bawahnya. Menghapus kategori memindahkan soal dan subkategorinya ke kategori induk.

- **Tipe soal:** pilihan ganda (satu/lebih dari satu jawaban), benar/salah, isian singkat (wildcard `*`), numerik (toleransi, satuan, koma desimal), menjodohkan, esai, deskripsi, cloze (isian rumpang, sintaks Moodle `{1:SHORTANSWER:=...}`).
- **Versi:** setiap perubahan disimpan sebagai versi baru; versi lama tetap ada dan bisa dilihat di halaman pratinjau. Attempt kuis merujuk versi yang dipakai saat dimulai.
- **Keamanan teks:** semua teks HTML dibersihkan dengan HTML Purifier saat disimpan (skrip, atribut `on*`, dan URL `javascript:` dibuang). File soal (gambar) disajikan setelah cek hak akses dengan `Content-Security-Policy: sandbox`; file selain gambar raster selalu diunduh, tidak dirender.
- **Impor Moodle XML** (`Bank soal → Impor Moodle XML`): diproses worker. File divalidasi utuh dulu; XML rusak, berisi DOCTYPE/entitas (XXE, billion laughs), atau bukan `<quiz>` ditolak tanpa ada soal yang tersimpan. Dibaca streaming soal demi soal (aman untuk file besar). Didukung: semua tag soal tipe di atas, fraction desimal/negatif, kategori (`$course$/top/...`, dibuat sebagai subkategori dari kategori tujuan; impor ulang tidak menggandakan kategori), gambar base64 + `@@PLUGINFILE@@`, petunjuk, tag, semua varian cloze. Tipe lain (calculated, random, ddwtos, …) dilewati dan dicantumkan di laporan beserta alasannya.
- **Ekspor Moodle XML** (`Ekspor kategori ini`): kategori terpilih (opsional beserta subkategorinya), lengkap dengan gambar. File ekspor bisa diimpor kembali ke Moodle atau ke kelas lain di LMS ini dengan hasil identik.
- Batas ukuran file impor mengikuti `UPLOAD_MAX_MB` (dan `upload_max_filesize`/`post_max_size` PHP).

### Kuis

Guru menambah kuis dari halaman kelas (**+ Tambah kuis** di bawah topik). Halaman kuis punya tab **Pengaturan · Soal · Hasil · Penilaian esai · Statistik**.

- **Pengaturan:** waktu buka/tutup, batas waktu (menit), jumlah kesempatan, metode nilai akhir (tertinggi, rata-rata, pertama, terakhir), nilai maksimum, soal per halaman (bawaan 1 soal per halaman), acak urutan soal dan pilihan jawaban, apa yang boleh dilihat siswa di tinjauan (jawaban, nilai, kunci, umpan balik; terpisah untuk "setelah dikirim" dan "setelah kuis ditutup"), kata sandi kuis, batasan IP/subnet, dan kebijakan pindah tab.
- **Soal:** ambil dari bank soal kelas, atau tambah *soal acak* dari suatu kategori (setiap siswa mendapat soal berbeda, tanpa soal kembar dalam satu attempt). Urutan diatur dengan drag & drop, bobot per soal bisa diubah. Begitu ada siswa yang mengerjakan, susunan soal dikunci.
- **Mengerjakan:** saat attempt dimulai, susunan soal (versi soal, urutan acak, pembagian halaman) dibekukan. Mengubah soal di bank sesudahnya tidak memengaruhi attempt yang sedang berjalan. Batas waktu dihitung server: `min(mulai + batas waktu, waktu tutup)`. Jawaban yang tiba sampai 15 detik setelah batas masih diterima (latensi jaringan).
- **Autosave:** jawaban disimpan ke browser (localStorage) setiap kali berubah dan dikirim ke server setiap 30 detik, saat pindah halaman, dan saat tab ditutup. Setiap jawaban membawa nomor urut (`seq`), jadi jawaban lama dari tab lain atau dari kiriman ulang tidak pernah menimpa jawaban yang lebih baru. Saat koneksi putus, siswa melihat peringatan; jawaban tetap aman di browser dan dikirim ulang otomatis.
- **Pindah tab/jendela:** `off` (tidak dicatat), `log` (dicatat untuk guru), `warn` (dicatat + peringatan ke siswa), `autosubmit` (dikirim otomatis setelah N kali). Jumlahnya tampil di halaman Hasil. Ini deteksi di browser, bukan pengawasan ujian yang tidak bisa diakali.
- **Penilaian:** soal objektif dinilai otomatis oleh worker setelah dikirim. Esai dinilai guru di **Penilaian esai** per soal (banyak siswa sekaligus). Nilai soal mana pun bisa diubah dari halaman tinjauan attempt. Setiap penilaian manual, perubahan nilai, dan penghapusan attempt dicatat di log audit. Nilai akhir = `max(0, skor) / skor maksimum × nilai maksimum`, lalu digabung menurut metode nilai akhir.
- **Buku nilai:** tombol **Nilai** di halaman kelas. Guru melihat semua siswa × semua kuis dan bisa mengunduh Excel (`.xlsx`) atau CSV (UTF-8 dengan BOM, desimal titik). Siswa hanya melihat nilainya sendiri, dan hanya untuk kuis yang tinjauannya mengizinkan "Nilai".
- **Nilai akhir:** rata-rata berbobot dari kuis, paket SCORM, dan **kolom nilai manual**. Setiap kolom dinormalkan ke 0–100. Bobot per kolom (bawaan 1, bobot 0 = tidak dihitung), KKM per kelas (bawaan 75), dan keterangan Tuntas/Belum tuntas. Nilai kosong dilewati atau dihitung 0, sesuai pengaturan. Kolom manual diisi di tabel atau diimpor dari CSV/XLSX (`username`, `nilai`; semua baris benar atau tidak ada yang disimpan; templat berisi daftar siswa). Nilai akhir ikut diekspor dan bisa ditampilkan ke siswa.
- **Statistik:** indeks kesukaran (rata-rata persentase skor) dan daya beda (kelompok atas − bawah 27%) per soal, dihitung dari attempt pertama yang sudah dinilai per siswa.
- **Worker wajib berjalan.** Worker menilai attempt yang dikirim dan mengirim otomatis attempt yang waktunya habis (cek Redis tiap 5 detik, sapu database tiap menit). Tanpa worker, attempt yang kehabisan waktu baru difinalisasi saat siswa membuka kuis lagi, dan nilai belum muncul.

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
STORAGE_SERVE=php php -S localhost:8000 -t public public/index.php   # server pengembangan (tanpa Nginx)
php bin/console worker             # di terminal lain
```

## Perintah konsol

| Perintah | Fungsi |
|---|---|
| `bin/console migrate` | Menerapkan migrasi di `migrations/*.sql` (idempoten) |
| `bin/console seed [--siswa=1700]` | Mengisi data contoh (idempoten). Tiga kelas pertama mendapat 12 soal dan dua kuis contoh: latihan tanpa batas waktu dan ulangan 60 menit. Ditolak bila `APP_ENV=production` (kecuali `--paksa`) karena membuat akun bersandi umum |
| `bin/console admin:create --username=… --nama="…"` | Membuat akun admin dengan sandi sementara acak (ditampilkan sekali, wajib diganti saat masuk). Dipakai untuk admin pertama di produksi |
| `bin/console security:check` | Memeriksa kesiapan produksi: `APP_ENV`, `APP_DEBUG`, `APP_KEY`, cookie Secure, HTTPS, akun contoh bersandi bawaan, admin aktif. Exit 1 bila ada yang gagal |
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
| `STORAGE_DRIVER` | `local` | `local` (disk) atau `s3` (S3-compatible: MinIO, Wasabi, AWS). Jika app berjalan di lebih dari satu server, `local` harus berupa volume bersama |
| `STORAGE_PATH` | `storage/app` | Lokasi file unggahan untuk driver `local` (di luar web root) |
| `STORAGE_SERVE` | `xaccel` | `xaccel` = file dialirkan Nginx setelah cek hak akses (produksi). `php` = dialirkan PHP (hanya untuk `php -S`) |
| `UPLOAD_MAX_MB` | `50` | Batas ukuran unggahan materi. `upload_max_filesize`/`post_max_size` PHP dan `client_max_body_size` Nginx harus lebih besar |
| `S3_ENDPOINT`, `S3_REGION`, `S3_BUCKET`, `S3_KEY`, `S3_SECRET`, `S3_PATH_STYLE` | –, `us-east-1`, `lms`, –, –, `true` | Untuk driver `s3`. Unduhan diarahkan ke URL presigned 10 menit; konten HTML tetap dialirkan PHP agar header sandbox terpasang |
| `OFFICE_CONVERT` | `auto` | `auto` = konversi DOC/PPT ke PDF jika LibreOffice ada, `off` = tanpa konversi (hanya unduhan) |
| `SOFFICE_BINARY` | `soffice` | Nama atau path biner LibreOffice |
| `OFFICE_TIMEOUT` | `180` | Batas detik per konversi. Proses yang melewati batas dibunuh dan tidak dicoba ulang |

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

Langkah pemasangan dari nol ada di [`docs/instalasi-produksi.md`](docs/instalasi-produksi.md). Tuning PHP-FPM, Nginx, PostgreSQL, PgBouncer, dan Redis untuk 1.700 pengguna, beserta hasil load test, ada di [`docs/tuning.md`](docs/tuning.md). Pokok-pokoknya:

1. `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, dan `APP_KEY` acak.
2. `composer install --no-dev --classmap-authoritative`
3. Nginx dengan HTTPS, gzip, dan cache aset panjang (`deploy/nginx/production.conf`). Lokasi `/_files/` dan `/_konten/` harus `internal`. `/_konten/` wajib membawa header `Content-Security-Policy: sandbox ...`, dan `/_files/` wajib meneruskan CSP dari PHP (`add_header Content-Security-Policy $upstream_http_content_security_policy always;`) plus `X-Content-Type-Options: nosniff`, karena nginx tidak meneruskan header itu setelah `X-Accel-Redirect`.
4. PHP-FPM + OPcache (`deploy/php/www.conf`, `php.ini`, `production.ini`), PostgreSQL (`deploy/postgres/postgresql.conf`). Aplikasi menyambung ke PgBouncer (`deploy/pgbouncer/`, `DB_PORT=6432`).
5. `bin/console worker` dijalankan oleh systemd (`deploy/systemd/lms-worker.service`, selalu restart). Worker **wajib** berjalan selama ujian: worker menilai attempt dan mengirim otomatis attempt yang waktunya habis. Worker juga menjalankan konversi LibreOffice (satu konversi per proses worker, sekitar 200–300 MB RAM saat berjalan).
6. Setiap kali deploy: `bin/console migrate`, hapus container terkompilasi `rm -rf storage/cache/di`, lalu `systemctl reload php8.3-fpm` (OPcache produksi tidak memeriksa perubahan file, lihat `deploy/php/production.ini`), dan restart worker.
7. Admin pertama dibuat dengan `bin/console admin:create`, **bukan** `bin/console seed`. Sebelum dipakai, `bin/console security:check` harus lulus semua.

## Load test

Hasil 2026-12-07 (1.700 siswa serentak, 4 vCPU, konfigurasi `deploy/`): p95 **113 ms**, error **0%**, 1.700 ujian terkirim, **0 jawaban hilang** dari 51.000 (`bin/console loadtest:verify`). Generator beban berjalan di mesin yang sama dengan server; ulangi dengan k6 dari mesin terpisah sebelum ujian pertama.

```bash
bin/console seed --siswa=1700 && bin/console loadtest:prepare     # di server uji
BASE_URL=... COURSE_ID=.. QUIZ_ID=.. VUS=1700 k6 run loadtest/exam.js   # dari mesin lain
bin/console loadtest:verify --kuis=..                                # exit 0 = lulus
```

Skenario dan opsi: [`loadtest/README.md`](loadtest/README.md). Konfigurasi, analisis query, batas ukuran, NAT sekolah, dan pemantauan saat ujian: [`docs/tuning.md`](docs/tuning.md). Angka lengkap: `loadtest/results/`.

## Struktur folder

```
app/          kode PHP (namespace App\)
  Console/    perintah CLI
  Domain/     logika bisnis per modul (User, Course, Material, Question, Job, ...)
  Http/       controller, middleware, session, view
  Infra/      Db, Redis, Queue, RateLimiter, Audit, Config, Storage
  Jobs/       handler job background
  Worker/     worker antrean
bin/console   entrypoint CLI
config/       container, middleware, routes, jobs
migrations/   skema database (SQL)
public/       web root (index.php, assets)
templates/    template Twig
tests/        PHPUnit (Unit, Integration, fixtures)
deploy/       konfigurasi produksi nginx, php, postgres, pgbouncer, redis
loadtest/     skenario k6 + runner Node, hasil load test
docs/         desain, rencana, tuning.md
```
