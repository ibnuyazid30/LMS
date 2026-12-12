# Keamanan

Dokumen ini untuk admin sekolah dan pengelola server. Isinya: apa yang dilindungi, kontrol yang sudah ada, daftar periksa sebelum dipakai, dan apa yang harus dilakukan bila terjadi masalah. Langkah pemasangan ada di [instalasi-produksi.md](instalasi-produksi.md).

## 1. Yang dilindungi

Tiga hal dianggap kegagalan walaupun aplikasinya "jalan":

| Risiko | Kontrol utama |
|---|---|
| Jawaban siswa hilang karena koneksi putus atau server sibuk | Setiap autosave langsung disimpan ke PostgreSQL (`synchronous_commit=on`) dan dicadangkan di browser (localStorage). Jawaban lama tidak bisa menimpa yang baru (nomor urut per soal). Load test 1.700 siswa: 0 dari 51.000 jawaban hilang ([tuning.md](tuning.md)). |
| Konten HTML unggahan guru membaca sesi/cookie LMS | Konten disajikan di `/konten/…` dengan token bertanda tangan (berlaku 6 jam), di dalam `<iframe sandbox>` **tanpa** `allow-same-origin`, dan dengan header `Content-Security-Policy: sandbox`. Konten mendapat origin kosong sehingga tidak bisa membaca cookie maupun storage LMS, termasuk bila dibuka langsung di tab baru. |
| Siswa melihat attempt atau kelas milik orang lain | Setiap rute memeriksa peran dan keanggotaan kelas, dan setiap ID di URL atau formulir diperiksa kepemilikannya. Tes `AuthorizationMatrixTest` mencoba **semua rute** dengan semua peran dan dengan ID milik kelas lain. Rute baru wajib terdaftar di tes ini. |

## 2. Kontrol yang ada

**Login dan sandi**
- Sandi di-hash dengan argon2id (memori 19 MiB, 2 iterasi). Satu hash butuh sekitar 25 ms per inti CPU: cukup lambat untuk menghambat tebak sandi, tetapi 1.700 login dalam 3 menit tetap lancar (p95 login 171 ms saat load test). Sandi minimal 8 karakter.
- Batas login: 5 kegagalan per username dan 300 kegagalan per IP, masing-masing per 5 menit (`LOGIN_MAX_PER_USERNAME`, `LOGIN_MAX_PER_IP`). Batas per IP sengaja tinggi karena seluruh lab biasanya keluar lewat satu IP publik.
- Pesan dan waktu respons untuk username yang tidak ada sama dengan sandi yang salah, sehingga username tidak bisa ditebak dari situ.
- Ganti sandi sendiri: maksimal 5 kegagalan sandi lama per 5 menit.
- Akun hasil impor CSV dan akun yang sandinya direset admin **wajib mengganti sandi** saat masuk.

**Sesi**
- Sesi disimpan di Redis. Cookie `HttpOnly`, `SameSite=Lax`, dan `Secure` (bila `SESSION_SECURE_COOKIE=true`). ID sesi diganti saat login. Sesi habis setelah 8 jam (`SESSION_LIFETIME`).
- **Ganti atau reset sandi mengakhiri semua sesi lain pengguna itu.** Sesi tempat sandi diganti tetap masuk. Siswa yang sandinya direset di tengah ujian melihat pesan "Sesi berakhir — muat ulang halaman lalu masuk lagi"; jawabannya tetap aman di database dan di perangkatnya, lalu terkirim setelah ia masuk lagi.
- Akun yang dinonaktifkan langsung keluar pada permintaan berikutnya.

**Paket SCORM**
- Paket SCORM disajikan seperti konten HTML: dari `/konten/…`, di iframe `sandbox` tanpa `allow-same-origin`, dengan `Content-Security-Policy: sandbox`. API SCORM disisipkan ke file pembuka paket, dan hanya bila tautannya membawa token peluncuran per siswa. Token itu bertanda tangan HMAC dengan `APP_KEY`, terikat ke folder paket, dan berlaku 6 jam. File pembuka yang berisi data siswa dikirim dengan `Cache-Control: no-store`.
- Paket tidak pernah menghubungi server LMS secara langsung. Data dikirim lewat `postMessage` ke halaman materi. Halaman materi hanya menerima pesan dari bingkai paketnya sendiri (`e.source`), lalu menyimpannya dengan sesi dan token CSRF siswa.
- Server hanya menerima data dari siswa yang terdaftar di kelas, untuk materi SCORM yang tampil di kelas itu. Guru dan admin selalu dalam mode pratinjau (403). Batasnya: kiriman maksimal 128 KB dan 500 elemen; nama elemen harus `cmi.…`; `suspend_data` maksimal 64 KB; nilai lain maksimal 4 KB. Kiriman yang melanggar ditolak dengan 422.
- Nama dan data siswa ditulis ke halaman paket sebagai JSON yang karakter `<`, `>`, `&`, dan tanda kutipnya di-escape, sehingga tidak bisa menutup tag `<script>`.

**Permintaan dan halaman**
- Semua POST wajib membawa token CSRF (field `_csrf` atau header `X-CSRF-Token`). Token yang ditulis ke halaman disamarkan per respons, sehingga kompresi gzip tidak membocorkannya (serangan BREACH).
- Header di semua halaman: CSP ketat (skrip hanya dari server sendiri, tanpa inline), `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy`, dan HSTS (1 tahun).
- Teks soal dan materi HTML inline disanitasi dengan HTML Purifier. Template Twig selalu meng-escape keluaran.
- Semua query memakai prepared statement.
- Di produksi (`APP_DEBUG=false`), error hanya menampilkan pesan umum; detailnya masuk log server.

**Berkas**
- Jenis berkas diperiksa dari isinya (`finfo`), bukan dari nama. Dokumen Office diperiksa struktur ZIP-nya.
- Berkas disimpan dengan nama acak di luar web root. Hak akses diperiksa PHP, lalu berkas dialirkan nginx (`X-Accel-Redirect`, lokasi `internal`).
- ZIP materi HTML ditolak bila berisi path absolut, `..`, symlink, atau berkas berbahaya, dan ada batas jumlah serta total ukuran hasil ekstrak (anti zip-bomb).
- Impor Moodle XML menolak dokumen ber-DOCTYPE dan tidak mengakses jaringan (anti XXE/billion laughs).

**Ujian**
- Batas waktu dihitung server; jawaban diterima sampai batas waktu + 15 detik.
- Kata sandi kuis dan batas alamat IP (misalnya hanya jaringan lab) tersedia per kuis.
- Deteksi pindah tab hanya **pencegah**, bukan anti-curang yang sempurna: siswa tetap bisa memakai perangkat lain. Guru melihat jumlah dan waktu pelanggaran di halaman hasil.

**Jejak audit**

Tabel `audit_logs` mencatat:
- pengguna: buat, ubah, reset sandi, ganti sandi, impor CSV;
- kelas: buat, hapus, lepas rombel, keluarkan anggota; rombel: hapus;
- soal: buat, ubah, hapus, impor/ekspor;
- kuis: buat, ubah, hapus;
- nilai: nilai manual, ubah nilai, hapus attempt, ekspor buku nilai.

Setiap entri menyimpan pelaku, waktu, IP, dan data perubahan.

## 3. Daftar periksa sebelum dipakai

- [ ] `bin/console security:check` menampilkan semua butir `[OK]`. Perintah ini memeriksa `APP_ENV`, `APP_DEBUG`, `APP_KEY`, cookie Secure, HTTPS, akun contoh bersandi bawaan, dan admin aktif.
- [ ] Hanya port 22, 80, dan 443 yang terbuka (`sudo ufw status`). PostgreSQL, PgBouncer, Redis, dan PHP-FPM hanya mendengarkan di `127.0.0.1`.
- [ ] `bin/console seed` **tidak pernah** dijalankan di server produksi.
- [ ] Sertifikat HTTPS terpasang dan perpanjangan otomatis aktif (`sudo certbot renew --dry-run`).
- [ ] Backup database harian berjalan dan **sudah pernah dicoba restore**.
- [ ] Jumlah akun admin sesedikit mungkin, dan setiap admin memakai sandi panjang yang tidak dipakai di tempat lain.
- [ ] Untuk ujian di lab: isi **Batasi alamat IP** pada kuis dengan subnet lab.

## 4. Membaca jejak audit

```bash
sudo -u postgres psql lms
```

```sql
-- 50 kejadian terakhir
SELECT a.created_at, u.username, a.action, a.entity_type, a.entity_id, a.ip, a.data
FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
ORDER BY a.id DESC LIMIT 50;

-- Siapa mengubah nilai di kuis tertentu
SELECT a.created_at, u.username, a.action, a.data
FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
WHERE a.action IN ('grade.manual', 'grade.override', 'attempt.delete') AND (a.data->>'quiz_id')::int = 12
ORDER BY a.id;
```

Entri `user.create` dengan `"via": "console"` berasal dari `bin/console admin:create`.

## 5. Bila terjadi masalah

| Kejadian | Langkah |
|---|---|
| Sandi siswa atau guru diketahui orang lain | Admin: **Pengguna → (nama) → Reset password**. Semua sesi orang itu langsung berakhir. |
| Akun admin diduga disusupi | Dari server, buat admin baru (`bin/console admin:create`). Masuk dengan admin baru, nonaktifkan akun yang disusupi, lalu periksa `audit_logs` sejak waktu kejadian (pengguna baru, reset sandi, perubahan nilai). |
| `APP_KEY` bocor | Ganti `APP_KEY` di `.env`, lalu reload PHP-FPM. Yang terdampak hanya tautan konten HTML yang sedang terbuka (berlaku maksimal 6 jam); siswa cukup memuat ulang halaman. |
| Server dicurigai disusupi | Matikan akses publik (`ufw deny 443`), amankan backup terakhir yang bersih, pasang ulang server dari nol, restore backup, lalu ganti semua sandi database, sandi admin, dan `APP_KEY`. |
| Nilai diubah tanpa izin | Lihat `audit_logs` (bagian 4) untuk pelaku dan nilai sebelumnya. Perbaiki lewat **Penilaian** atau **Hasil**. |

## 6. Batasan yang diketahui

- Belum ada verifikasi dua langkah (2FA) dan login SSO (memang bukan tujuan v1).
- Guru bisa menghubungkan rombel mana pun ke kelas yang ia ampu. Daftar rombel tidak dianggap rahasia.
- Konten HTML guru boleh menjalankan JavaScript di dalam sandbox. Konten itu tidak bisa membaca data LMS, tetapi tetap bisa menampilkan apa saja di dalam bingkainya. Guru bertanggung jawab atas isi yang diunggahnya.
- Nilai paket SCORM dilaporkan oleh browser siswa (begitu pula di LMS lain yang mendukung SCORM). Siswa yang paham alat pengembang browser bisa memalsukan nilainya sendiri. Untuk penilaian penting seperti ujian, gunakan kuis LMS, yang dinilai di server.
- Siswa yang mengirim dari dua tab sekaligus: jawaban yang tiba beberapa milidetik setelah attempt dikirim bisa tersimpan tetapi tidak ikut dinilai.
- Jejak audit belum punya halaman sendiri; baca lewat SQL (bagian 4).
