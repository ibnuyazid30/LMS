# Panduan admin sekolah

Admin mengelola akun, rombel, dan kelas. Menu admin ada di bilah atas: **Pengguna**, **Rombel**, **Kelas**, **Impor**. Pemasangan server ada di [instalasi-produksi.md](instalasi-produksi.md), dan hal keamanan di [keamanan.md](keamanan.md).

## Istilah

- **Rombel**: rombongan belajar, misalnya `XI-IPA-2`. Isinya daftar siswa.
- **Kelas**: satu mata pelajaran untuk satu rombel, misalnya `MTK-XI-IPA-2` (setara *course* di Moodle). Kelas punya guru dan siswa.
- **Peran**: `admin`, guru (`teacher`), atau siswa (`student`). Satu akun punya satu peran.

## Urutan awal tahun ajaran

1. Buat **rombel** (menu **Rombel → Rombel baru**): kode, nama, tahun ajaran.
2. Buat **kelas** (menu **Kelas → Kelas baru**): kode kelas, nama, tahun ajaran, deskripsi.
3. Impor **pengguna** sekaligus dengan CSV (menu **Impor**). Kolom `rombel` mengisi rombel, dan kolom `kelas` meng-enrol guru atau siswa ke kelas.
4. Hubungkan rombel ke kelas, kecuali sudah lewat CSV: buka kelas → **Anggota** → pilih rombel → **Hubungkan**. Semua siswa rombel itu ter-enrol, dan siswa yang kelak ditambahkan ke rombel ikut ter-enrol otomatis.

## Impor pengguna (CSV)

Menu **Impor** → pilih berkas → **Unggah & proses**. Gunakan **Unduh contoh CSV** sebagai templat.

```
nama,username,email,password,peran,kelas,rombel
Siti Aminah,siti.aminah,,Awal12345,siswa,,X-IPA-1
Budi Santoso,budi.guru,budi@sekolah.sch.id,Guru12345,guru,"MTK-X-IPA-1;MTK-X-IPA-2",
```

- Berkas dari Excel bisa langsung dipakai: pemisah `;` atau `,` dan encoding Windows juga diterima.
- `peran` diisi `siswa`, `guru`, atau `admin`. Kolom `kelas` dan `rombel` berisi kode, boleh lebih dari satu dipisah `;`.
- Username yang sudah ada akan diperbarui. Sandinya hanya diubah bila kolom `password` diisi.
- Semua akun yang sandinya diatur lewat impor **wajib mengganti sandi** saat pertama masuk.
- Impor berjalan di latar belakang. Halaman hasil menampilkan baris yang gagal beserta alasannya, dan baris gagal bisa diunduh sebagai CSV untuk diperbaiki lalu diimpor ulang.

## Mengelola akun

Menu **Pengguna**: cari berdasarkan nama atau username, lalu klik nama untuk mengubah data.

- **+ Tambah**: isi nama lengkap, username (huruf kecil, angka, titik, garis bawah, minus; 3–50 karakter), peran, dan password awal (minimal 8 karakter).
- **Reset password**: biarkan kolom kosong agar sistem membuat sandi acak (ditampilkan **sekali**, segera catat), atau isi sandi baru. Pengguna wajib menggantinya saat masuk, dan **semua sesinya yang sedang aktif langsung berakhir**.
- **Akun aktif**: hapus centangnya untuk menonaktifkan akun (misalnya siswa pindah). Akun nonaktif langsung keluar dan tidak bisa masuk lagi, tetapi nilai dan attempt-nya tetap tersimpan.
- Bila siswa terkunci karena salah sandi 5 kali, ia bisa mencoba lagi setelah 5 menit, atau admin langsung mereset sandinya.

## Rombel

Menu **Rombel** → pilih rombel:
- **Tambahkan**: tempel daftar username, satu per baris.
- **Keluarkan**: mengeluarkan siswa dari rombel. Siswa itu juga keluar dari kelas yang ter-enrol lewat rombel tersebut, kecuali ia ada di rombel lain yang juga terhubung ke kelas itu.
- **Hapus rombel**: rombel dihapus, dan enrol yang berasal darinya ikut dilepas.

## Kelas

- Menu **Kelas**: buat, ubah, dan **Hapus kelas**. Menghapus kelas menghapus seluruh isinya (materi, kuis, nilai) dan **tidak bisa dibatalkan**. Unduh dulu buku nilainya (kelas → **Nilai → Unduh Excel**).
- Guru ditambahkan ke kelas lewat CSV (kolom `kelas`) atau dari halaman kelas → **Anggota** → isi username, pilih peran **Guru** → **Tambahkan**.
- Admin bisa membuka dan mengelola semua kelas seperti guru kelas itu.

## Hari ujian bersama

Sehari sebelumnya:
- Pastikan semua siswa peserta ter-enrol di kelas ujian (**Anggota**) dan bisa masuk. Reset sandi siswa yang lupa **sebelum** hari H.
- Minta guru menguji kuisnya dengan akun siswa uji: batas waktu, kata sandi kuis, dan batas IP lab.
- Minta pengelola server menjalankan `bin/console security:check` dan memastikan worker berjalan (lihat [tuning.md](tuning.md), bagian Pemantauan saat ujian).

Saat ujian:
- Bila seorang siswa lupa sandi, **Reset password** aman dilakukan. Jawaban yang sudah tersimpan tidak hilang; siswa masuk dengan sandi baru, menggantinya, lalu melanjutkan ujian. Waktu ujian tetap berjalan selama itu.
- Jangan menonaktifkan akun atau menghapus kelas yang sedang dipakai ujian.
- Bila banyak siswa di satu lab tiba-tiba tidak bisa masuk karena "terlalu banyak percobaan", kemungkinan batas gagal login per IP tercapai. Lihat bagian NAT sekolah di [tuning.md](tuning.md).

## Jejak audit

Perubahan penting (akun, reset sandi, impor, hapus kelas, perubahan nilai) tercatat beserta pelaku, waktu, dan IP. Belum ada halaman untuk membacanya; pengelola server bisa membacanya dengan query di [keamanan.md](keamanan.md#4-membaca-jejak-audit).
