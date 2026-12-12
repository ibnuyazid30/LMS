# Instalasi produksi (Ubuntu 24.04, satu server)

Panduan ini memasang LMS dari nol di satu server **4 vCPU / 8 GB** untuk sekitar 1.700 siswa ujian serentak. Konfigurasi tiap komponen dan alasannya ada di [tuning.md](tuning.md), sedangkan hal-hal keamanan ada di [keamanan.md](keamanan.md).

Contoh di bawah memakai domain `lms.sekolah.sch.id` dan folder aplikasi `/var/www/lms`. Ganti keduanya sesuai sekolah Anda.

> Berkas di `deploy/` juga dipakai oleh Docker untuk pengembangan. Beberapa nilai di dalamnya ditulis untuk jaringan Docker (`0.0.0.0`, host `postgres`). Langkah di bawah menyebutkan nilai mana yang **harus diubah** untuk server biasa.

## 1. Paket sistem

```bash
sudo apt update
sudo apt install -y nginx postgresql-16 postgresql-contrib pgbouncer redis-server \
  php8.3-fpm php8.3-cli php8.3-pgsql php8.3-redis php8.3-mbstring php8.3-xml php8.3-zip php8.3-intl \
  composer git unzip certbot libreoffice-impress libreoffice-writer --no-install-recommends
```

LibreOffice hanya dibutuhkan untuk mengubah DOC/PPT menjadi PDF. Bila tidak dipasang, isi `OFFICE_CONVERT=off`; materi tetap bisa diunduh.

Firewall: buka hanya SSH, HTTP, dan HTTPS.

```bash
sudo ufw allow OpenSSH && sudo ufw allow 80/tcp && sudo ufw allow 443/tcp && sudo ufw enable
```

## 2. Kode aplikasi

```bash
sudo mkdir -p /var/www/lms && sudo chown $USER /var/www/lms
git clone <url-repo> /var/www/lms && cd /var/www/lms
composer install --no-dev --classmap-authoritative
cp .env.example .env
sudo chown -R www-data:www-data storage
```

## 3. PostgreSQL

```bash
sudo -u postgres createuser --pwprompt lms          # catat sandinya
sudo -u postgres createdb -O lms lms
sudo cp deploy/postgres/postgresql.conf /etc/postgresql/16/main/conf.d/lms.conf
sudo systemctl restart postgresql
sudo -u postgres psql lms -c 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements'
```

`CREATE EXTENSION` harus dijalankan oleh superuser (`postgres`), bukan oleh user `lms`.

## 4. PgBouncer

1. Salin `deploy/pgbouncer/pgbouncer.ini` ke `/etc/pgbouncer/pgbouncer.ini`, lalu **ubah** bagian `[databases]` dan `listen_addr`:
   ```ini
   [databases]
   lms = host=127.0.0.1 port=5432 dbname=lms

   [pgbouncer]
   listen_addr = 127.0.0.1
   ```
2. Isi `/etc/pgbouncer/userlist.txt` dengan hash SCRAM user `lms`:
   ```bash
   sudo -u postgres psql -Atc "SELECT '\"lms\" \"' || rolpassword || '\"' FROM pg_authid WHERE rolname = 'lms'" \
     | sudo tee /etc/pgbouncer/userlist.txt
   sudo systemctl restart pgbouncer
   ```

## 5. Redis

Salin `deploy/redis/redis.conf` ke `/etc/redis/redis.conf`, lalu **ubah** `bind 0.0.0.0` menjadi `bind 127.0.0.1`. Redis menyimpan sesi login, jadi port 6379 tidak boleh terbuka ke jaringan.

```bash
sudo systemctl restart redis-server
```

## 6. PHP-FPM

```bash
sudo cp deploy/php/php.ini /etc/php/8.3/fpm/conf.d/90-lms.ini
sudo cp deploy/php/production.ini /etc/php/8.3/fpm/conf.d/95-lms-production.ini
sudo cp deploy/php/www.conf /etc/php/8.3/fpm/pool.d/www.conf
```

Di `/etc/php/8.3/fpm/pool.d/www.conf`, **ubah** `listen = 0.0.0.0:9000` menjadi `listen = 127.0.0.1:9000`, lalu `sudo systemctl restart php8.3-fpm`.

## 7. File `.env`

| Variabel | Nilai produksi |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://lms.sekolah.sch.id` |
| `APP_KEY` | hasil `openssl rand -base64 48` |
| `SESSION_SECURE_COOKIE` | `true` |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `6432` (PgBouncer) |
| `DB_PASSWORD` | sandi user `lms` |
| `ASSET_VERSION` | kosongkan (dihitung otomatis) |

Daftar lengkap variabel ada di [README](../README.md#konfigurasi-env).

Lalu buat tabel:

```bash
sudo -u www-data php bin/console migrate
```

## 8. Admin pertama

**Jangan jalankan `bin/console seed` di produksi.** Perintah itu membuat 1.700 siswa contoh dan akun guru dengan sandi yang diketahui umum, dan memang ditolak saat `APP_ENV=production`.

```bash
sudo -u www-data php bin/console admin:create --username=admin.sekolah --nama="Admin Sekolah"
```

Sandi sementara ditampilkan sekali. Admin wajib menggantinya saat pertama masuk.

## 9. Nginx dan HTTPS

```bash
sudo mkdir -p /var/www/letsencrypt
sudo cp deploy/nginx/production.conf /etc/nginx/sites-available/lms
sudo ln -s /etc/nginx/sites-available/lms /etc/nginx/sites-enabled/lms && sudo rm -f /etc/nginx/sites-enabled/default
```

Sertifikat belum ada pada pemasangan pertama, sehingga blok `listen 443` belum bisa dimuat. Caranya:

1. Beri tanda komentar sementara pada blok server 443.
2. Jalankan `sudo nginx -t && sudo systemctl reload nginx`.
3. Ambil sertifikat:
   ```bash
   sudo certbot certonly --webroot -w /var/www/letsencrypt -d lms.sekolah.sch.id
   ```
4. Buka kembali komentar blok 443, lalu `sudo nginx -t && sudo systemctl reload nginx`.

Perpanjangan otomatis berjalan lewat timer certbot. Agar nginx memuat sertifikat baru, tambahkan `deploy-hook = systemctl reload nginx` di `/etc/letsencrypt/cli.ini`.

Ganti `server_name` dan path sertifikat di berkas konfigurasi bila domain Anda berbeda.

## 10. Worker

```bash
sudo cp deploy/systemd/lms-worker.service /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now lms-worker
systemctl status lms-worker
```

Worker **wajib** berjalan selama ujian. Tugasnya: menilai attempt, mengirim otomatis attempt yang waktunya habis, impor CSV/XML, dan konversi dokumen. Unit ini memakai `ProtectHome=true`, jadi bila aplikasi dipasang di bawah `/home`, hapus baris itu.

## 11. Periksa

```bash
sudo -u www-data php bin/console security:check     # semua butir harus [OK]
curl -s https://lms.sekolah.sch.id/health            # ok
```

Masuk sebagai admin, ganti sandi, lalu buat pengguna lewat **Impor** (CSV) atau **Pengguna → + Tambah**. Lihat [panduan admin](panduan-admin.md).

## 12. Backup

Contoh cron untuk user `postgres` (`sudo crontab -u postgres -e`):

```cron
0 2 * * * pg_dump -Fc lms > /var/backups/lms/lms-$(date +\%F).dump && find /var/backups/lms -name 'lms-*.dump' -mtime +14 -delete
```

Backup juga folder unggahan `storage/app` (misalnya dengan `tar` atau `rsync` ke server lain). Simpan minimal satu salinan di luar server. Cara restore ada di [README](../README.md#backup--restore).

## 13. Memperbarui aplikasi

```bash
cd /var/www/lms
git pull && composer install --no-dev --classmap-authoritative
sudo -u www-data php bin/console migrate
sudo rm -rf storage/cache/di                 # container PHP-DI terkompilasi
sudo systemctl reload php8.3-fpm            # OPcache tidak memeriksa perubahan berkas
sudo systemctl restart lms-worker
sudo -u www-data php bin/console security:check
```

Versi aset JS/CSS berubah otomatis, jadi browser siswa langsung memuat berkas baru. **Jangan memperbarui aplikasi saat ujian berlangsung.**
