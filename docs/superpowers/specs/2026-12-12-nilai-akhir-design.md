# Nilai akhir berbobot, KKM, dan kolom nilai manual

Status: disetujui pengguna ("Sesuai. Kerjakan sampai selesai"), 12 Des 2026.

## Maksud

Guru perlu satu angka **nilai akhir** per siswa untuk rapor, dihitung dari kuis, paket SCORM, dan nilai dari luar LMS
(tugas offline, praktik, ujian kertas), dengan bobot yang ia tentukan. Guru juga perlu memasukkan nilai dari luar LMS
secara massal lewat CSV/Excel, dan membawa semuanya keluar lewat ekspor.

## Tujuan

- Nilai akhir = rata-rata **berbobot** (opsi b yang dipilih pengguna) dari kolom buku nilai.
- KKM per kelas dan keterangan **Tuntas / Belum tuntas**.
- Kolom nilai manual: dibuat guru, diisi di tabel atau diimpor dari CSV/XLSX.
- Ekspor CSV/XLSX memuat kolom manual, Nilai akhir, dan Keterangan.
- Siswa melihat nilai akhir hanya bila guru mengizinkan.

Bukan tujuan: kategori berbobot (opsi c), predikat huruf A/B/C/D, impor yang menimpa nilai kuis atau SCORM,
penguncian nilai/rapor, riwayat perubahan nilai manual selain jejak audit.

Anti-tujuan: nilai akhir yang berubah diam-diam karena kolom kosong tanpa guru tahu aturannya; impor yang
menyimpan sebagian file lalu gagal di tengah.

## Pendekatan

- (a) Rata-rata biasa: tidak cukup untuk rapor, ditolak.
- **(b) Rata-rata berbobot per kolom: dipilih pengguna.**
- (c) Berbobot per kategori: lebih lengkap tetapi pengaturan lebih berat; bukan tujuan sekarang.

## Aturan perhitungan

- Setiap kolom diubah ke skala 0–100: `nilai ÷ nilai maksimal × 100` (kuis memakai `max_grade` kuis, SCORM sudah 0–100,
  kolom manual memakai nilai maksimal kolom).
- Bobot per kolom: angka ≥ 0, maksimal 1000, boleh desimal. Kolom tanpa bobot tersimpan berbobot **1** (jadi bawaannya
  rata-rata biasa). Bobot 0 = tidak dihitung.
- Nilai akhir = Σ(nilai0–100 × bobot) ÷ Σ(bobot kolom yang dihitung), dibulatkan 2 desimal.
- Nilai kosong: bawaannya **dilewati** (bobotnya tidak masuk penyebut). Pengaturan kelas "Nilai kosong dihitung 0"
  menghitungnya sebagai 0. Bila tidak ada kolom yang dihitung (semua kosong dan dilewati, atau semua bobot 0) →
  nilai akhir kosong (–), keterangan kosong.
- KKM per kelas 0–100, bawaan 75. Nilai akhir ≥ KKM → Tuntas, selain itu Belum tuntas.
- Semua kolom buku nilai ikut, termasuk kuis/paket yang disembunyikan; guru mengecualikan dengan bobot 0.

## Kolom nilai manual

- Guru membuat kolom: judul (wajib, ≤ 200 karakter) dan nilai maksimal (> 0, ≤ 1000, bawaan 100).
- Halaman kolom: tabel semua siswa dengan isian nilai; kosongkan isian = hapus nilai. Nilai < 0 atau > maksimal ditolak.
- Mengubah nilai maksimal tidak mengubah angka yang tersimpan; nilai yang melebihi maksimal baru ditolak saat
  mengganti maksimal (guru diberi tahu siswa mana).
- Menghapus kolom menghapus nilainya dan bobotnya.
- Impor CSV/XLSX ke satu kolom: kolom file `username` dan `nilai` (kolom lain seperti `nama` diabaikan; header tidak
  peka huruf besar). Pemisah `;` atau `,`, BOM, Windows-1252, desimal koma ("85,5") diterima. Sel nilai kosong =
  nilai siswa itu **tidak diubah**. Username yang bukan siswa kelas itu, nilai bukan angka, < 0, atau > maksimal
  → baris ditolak. **Semua atau tidak sama sekali**: bila ada baris ditolak, tidak ada yang disimpan dan guru melihat
  daftar baris yang salah. Maksimal 5.000 baris. Templat (CSV dan XLSX) bisa diunduh, berisi username, nama, dan nilai
  saat ini.

## Tampilan

- Buku nilai: di bawah judul tiap kolom tampil bobot dan persentasenya; kolom manual setelah SCORM; di kanan
  **Nilai akhir** dan **Keterangan**. Tombol **Pengaturan nilai akhir** dan **+ Kolom nilai manual**.
- Halaman pengaturan: bobot per kolom, KKM, "Nilai kosong dihitung 0", "Tampilkan nilai akhir ke siswa".
- Nilai saya (siswa): bila "Tampilkan nilai akhir ke siswa" aktif, tampil kolom manual (nilai/maks) dan kartu
  **Nilai akhir** dengan keterangan dan KKM. Bila tidak aktif, keduanya tidak tampil. *(Keputusan pelaksana: nilai
  manual ikut sakelar yang sama, karena guru biasanya memasukkannya menjelang rapor.)*
- Ekspor: setelah kolom SCORM, kolom manual "`<judul> (maks N)`", lalu "Nilai akhir" dan "Keterangan (KKM N)".

## Keamanan

Semua halaman dan aksi nilai akhir hanya untuk guru/admin kelas (CourseGuard::manage). Impor dicatat di jejak audit.
Sel CSV ekspor tetap dilindungi dari injeksi formula.

## Diserahkan ke pelaksana

Nama tabel/kelas, tata letak persis halaman, urutan kolom manual (urut dibuat).
