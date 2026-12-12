# Rancangan: paket SCORM sebagai materi

## Tujuan

Guru mengunggah paket SCORM (`.zip` dari iSpring, Articulate Storyline, Adobe Captivate, dan sejenisnya) sebagai materi. Siswa memainkannya di LMS, dan LMS mencatat status, nilai, waktu, serta posisi terakhir. Nilainya masuk ke buku nilai.

**Bukan tujuan versi ini:** banyak percobaan per siswa, navigasi/sequencing SCORM 2004, laporan per butir interaksi, xAPI/cmi5, dan H5P.

**Anti-tujuan:** konten paket tidak boleh bisa membaca data LMS atau bertindak atas nama siswa. Ini keputusan keamanan Fase 2 dan tetap berlaku.

## Pendekatan (dipilih: pilihan 2)

| Pilihan | Untung | Rugi |
|---|---|---|
| 1. Subdomain khusus konten | Paket berbingkai bertingkat (Articulate Rise) juga mencatat nilai | Sekolah butuh subdomain + sertifikat tambahan |
| **2. API disisipkan ke halaman pembuka, di bingkai terkunci yang ada** | Tanpa perubahan pemasangan | Paket yang mencari API dari bingkai anak tidak bisa mencatat nilai (tetap bisa dimainkan) |
| 3. Satu alamat dengan LMS | Semua paket berjalan | Skrip paket bisa bertindak sebagai siswa → ditolak |

Pengguna memilih **pilihan 2**. Pilihan 1 tetap terbuka untuk nanti: jembatan pesan yang sama bisa dipakai bila konten dipindah ke subdomain.

## Cara kerja

1. **Unggah.** Pada **+ Tambah materi**, guru memilih jenis baru **Paket SCORM (.zip)**.
   - ZIP diekstrak dengan `ZipExtractor` yang sudah ada (batas ukuran/jumlah, tolak `..` dan symlink).
   - `imsmanifest.xml` dibaca dengan parser aman (DOCTYPE ditolak, tanpa akses jaringan). Dari situ diambil versi (1.2 atau 2004 dari `schemaversion`) dan berkas pembuka: `href` resource SCO pertama di organization bawaan.
   - Paket tanpa manifest atau tanpa SCO ditolak dengan pesan jelas.
2. **Tampil.** Halaman materi memuat bingkai terkunci seperti konten HTML. Alamat bingkai menunjuk berkas pembuka dengan **token peluncuran per siswa**: tanda tangan atas (materi, pengguna, kedaluwarsa 6 jam).
3. **Sisip API.** Berkas pembuka disajikan PHP (bukan nginx), dengan `Cache-Control: no-store`. Di awal `<head>`, PHP menyisipkan:
   - data CMI siswa (JSON), sehingga `LMSGetValue` langsung berisi tanpa menunggu;
   - skrip `/assets/scorm-api.js` yang menyediakan `window.API` (1.2) dan `window.API_1484_11` (2004).
   Berkas lain dalam paket tetap disajikan seperti konten HTML sekarang.
4. **Simpan.** `LMSCommit`/`Commit`, `LMSFinish`/`Terminate`, dan perubahan nilai dikirim API lewat `postMessage` ke halaman materi.
   - Halaman materi (asal LMS, punya sesi dan token CSRF) memeriksa bahwa pesan datang dari bingkainya sendiri, lalu meneruskannya ke `POST /kelas/{c}/materi/{m}/scorm`.
   - Pengiriman dibatasi paling sering sekali per 10 detik, ditambah saat Finish/Terminate dan saat halaman ditutup (`keepalive`).
5. **Server memvalidasi:**
   - pengguna adalah siswa kelas itu;
   - nama elemen termasuk daftar elemen CMI yang dikenal;
   - `suspend_data` ≤ 64 KB dan muatan ≤ 128 KB;
   - nilai berada dalam rentang.
   Guru/admin yang membuka paket berada di **mode pratinjau**: API berjalan normal, tetapi tidak ada yang disimpan.

## Data

Migrasi `0006_scorm.sql`:
- `materials.kind` boleh `scorm`. Kolom baru: `scorm_version`, `scorm_launch`.
- Tabel `scorm_tracks`: satu baris per (materi, siswa). Isinya:
  - `status` (incomplete / completed / passed / failed);
  - `score_raw`, `score_min`, `score_max`, `score_scaled`, dan `best_grade` (0–100);
  - `total_time_sec`, `location`, `suspend_data`;
  - `cmi` (jsonb, elemen lain);
  - `first_at`, `updated_at`.
  Baris ikut terhapus bila materi dihapus.

## Nilai

- Nilai 0–100. Diambil dari `score.scaled` × 100 bila ada; bila tidak, dari `(raw − min) / (max − min)` × 100, dengan min = 0 dan max = 100 bila keduanya tidak dilaporkan.
- **`best_grade` = nilai tertinggi yang pernah dilaporkan**, sehingga membuka ulang paket tidak menurunkan nilai. (Keputusan saya.)
- Status SCORM 1.2 diambil dari `lesson_status`. Untuk SCORM 2004, gabungan `completion_status` dan `success_status`.
- Waktu: `total_time` = jumlah `session_time` dari setiap sesi.

## Tampilan

- **Siswa:** paket di halaman materi, dengan baris status di bawahnya ("Selesai · nilai 85"). **Nilai saya** memuat paket SCORM.
- **Guru:** tombol **Laporan** di halaman materi SCORM berisi daftar siswa beserta status, nilai, waktu belajar, dan terakhir dibuka.
- **Buku nilai:** paket SCORM menjadi kolom (maks 100) setelah kolom kuis, dan ikut ekspor Excel/CSV.

## Batasan yang dicatat di dokumentasi

- Paket berbingkai bertingkat (misalnya Articulate Rise) tetap tampil, tetapi tidak bisa mencatat nilai dengan pilihan 2. Laporan guru akan menunjukkan "belum ada data".
- Hanya SCO pertama yang dimainkan untuk paket multi-SCO. (Keputusan saya: ekspor iSpring/Storyline umumnya satu SCO.)
- Satu catatan per siswa; tidak ada "mulai ulang dari awal" pada versi ini.

## Diserahkan ke pembangun

Nama kelas dan berkas, isi daftar elemen CMI, gaya tampilan baris status, dan paket SCORM contoh untuk tes (dibuat sendiri, kecil, satu bingkai).
