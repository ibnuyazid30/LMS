# Panduan guru

Guru mengelola kelas yang ia ampu: topik, materi, bank soal, kuis, penilaian, dan buku nilai. Kelas yang Anda ampu tampil di **Beranda**. Akun dan anggota kelas biasanya diatur admin ([panduan admin](panduan-admin.md)).

## 1. Menyusun kelas

Buka kelas dari **Beranda**.

- **Tambah topik**: isi judul topik atau pertemuan (misalnya "Bab 1 — Bilangan"). Urutan topik bisa diubah dengan menggeser tanda ⋮⋮. **Hapus topik** juga menghapus isinya.
- Di setiap topik ada **+ Tambah materi** dan **+ Tambah kuis**.
- **Anggota**: daftar siswa dan guru kelas. Anda bisa menambahkan siswa satu per satu (**Tambahkan**), menghubungkan rombel (**Hubungkan**), atau melepasnya (**Lepas**).

## 2. Materi

**+ Tambah materi** → isi **Judul**, lalu pilih jenisnya:

- **Dokumen**: PDF, DOC/DOCX, PPT/PPTX, ODT/ODP. Dokumen Office diubah otomatis menjadi PDF agar bisa dibaca langsung di browser. Selama proses itu, siswa tetap bisa mengunduh berkas aslinya.
- **Konten HTML**: satu berkas `.html`, atau `.zip` yang berisi `index.html` beserta gambar, CSS, dan JS-nya (misalnya hasil ekspor alat pembuat media ajar). Konten ditampilkan dalam bingkai terpisah yang tidak bisa membaca data LMS.
- **Paket SCORM**: berkas `.zip` hasil ekspor iSpring, Articulate Storyline, Adobe Captivate, dan alat sejenis. Saat mengekspor, pilih format **SCORM 1.2** atau **SCORM 2004** (bukan "Web" atau "HTML5" saja). Paket harus berisi `imsmanifest.xml`. LMS mencatat untuk setiap siswa: status (Belum dibuka, Sedang dikerjakan, Selesai, Lulus, Tidak lulus), nilai, lama belajar, dan posisi terakhir. Saat siswa membuka paket lagi, paket bisa melanjutkan dari posisi itu.

Hapus centang **Tampilkan ke siswa** untuk menyiapkan materi tanpa langsung terlihat siswa. Klik **Unggah** untuk menyimpan.

### Paket SCORM

- Saat Anda (guru atau admin) membuka paket, paket berjalan dalam **mode pratinjau**: Anda bisa mencoba semuanya, tetapi kemajuan dan nilai Anda tidak disimpan.
- Tombol **Laporan** di halaman paket menampilkan semua siswa kelas beserta status, nilai, lama belajar, dan waktu terakhir membuka. Siswa yang belum membuka tetap tercantum dengan status "Belum dibuka".
- Nilai yang dicatat adalah **nilai tertinggi** yang pernah dilaporkan paket, dalam skala 0–100. Nilai ini masuk ke **Buku nilai** dan ekspor Excel/CSV sebagai kolom tersendiri.
- Status yang sudah Selesai, Lulus, atau Tidak lulus tidak kembali menjadi "Sedang dikerjakan" ketika siswa membuka ulang paket. Status Lulus juga tidak turun menjadi Tidak lulus.
- Lama belajar hanya bertambah bila paket menutup sesinya dengan benar, yaitu ketika siswa menekan tombol keluar/selesai di dalam paket.

Batasan yang perlu diketahui:

- **Paket dengan bingkai bertingkat** (misalnya Articulate Rise) tetap tampil, tetapi nilainya tidak tercatat. Untuk paket seperti itu, catat nilai lewat kuis LMS.
- **Paket berisi beberapa SCO**: hanya SCO pertama yang dijalankan. Ekspor paket sebagai satu SCO bila alat Anda menyediakan pilihan itu.
- **Mengganti berkas paket** (lewat **Ubah**) menghapus semua catatan siswa untuk paket itu, karena isi dan penilaian paket baru bisa berbeda. Ganti berkas sebelum siswa mulai mengerjakan.
- Nilai berasal dari browser siswa, sama seperti di LMS lain yang mendukung SCORM. Untuk penilaian penting seperti ujian, gunakan kuis LMS.

## 3. Bank soal

Menu kelas → **Bank soal**. Soal dikelompokkan per **kategori**, misalnya per bab.

- **+ Buat soal**: pilih tipe soal, lalu isi teks soal, nilai default, dan jawabannya. Tipe yang tersedia: pilihan ganda (satu atau banyak jawaban), benar/salah, isian singkat, numerik, menjodohkan, esai, deskripsi (teks tanpa jawaban), dan cloze (isian rumpang dalam teks).
- Mengubah soal menyimpan **versi baru** (**Simpan sebagai versi baru**). Siswa yang sudah mulai mengerjakan tetap memakai versi lama; versi baru dipakai attempt berikutnya.
- **Pindahkan** / **Hapus**: centang soal, pilih kategori tujuan, lalu klik tombolnya.

**Impor dari Moodle**

1. Di Moodle: Bank soal → Ekspor → format **Moodle XML**.
2. Di LMS: **Bank soal → Impor Moodle XML** → pilih berkas dan kategori tujuan.
3. Impor berjalan di latar belakang. Laporannya menampilkan jumlah soal yang masuk dan daftar **Soal yang dilewati** beserta alasannya (misalnya tipe soal yang belum didukung).

**Ekspor kategori ini** menghasilkan Moodle XML, sehingga soal bisa dibawa kembali ke Moodle atau ke kelas lain.

## 4. Membuat kuis

**+ Tambah kuis** di topik yang diinginkan. Halaman kuis punya tab **Pengaturan**, **Soal**, **Hasil**, **Penilaian esai**, dan **Statistik**.

**Pengaturan**

| Pengaturan | Keterangan |
|---|---|
| Judul, Petunjuk | Petunjuk tampil sebelum siswa mulai. |
| Tampilkan ke siswa | Hapus centang selama kuis masih disiapkan. |
| Dibuka / Ditutup | Di luar rentang ini siswa tidak bisa mulai. Attempt yang masih berjalan saat kuis ditutup akan dikirim otomatis. |
| Batas waktu (menit, 0 = tanpa batas) | Dihitung server sejak siswa mulai. Saat waktu habis, jawaban terakhir dikirim otomatis. |
| Kesempatan mengerjakan | Berapa kali siswa boleh mengerjakan. |
| Metode nilai akhir | Nilai tertinggi, Rata-rata, Percobaan pertama, atau Percobaan terakhir. |
| Nilai maksimum | Skala nilai kuis, misalnya 100. |
| Soal per halaman | Bawaan **1**: satu soal per halaman, seperti CBT. Siswa berpindah soal dengan **Berikutnya ›** atau lewat nomor soal. Isi 0 untuk menampilkan semua soal di satu halaman. |
| Acak urutan soal / Acak urutan pilihan jawaban | Urutan berbeda untuk setiap siswa. |
| Tinjauan | Apa yang boleh dilihat siswa (jawabannya, nilai, jawaban benar, umpan balik), **Setelah dikirim** dan/atau **Setelah kuis ditutup**. Untuk ujian, biasanya jawaban benar hanya ditampilkan setelah kuis ditutup. |
| Kata sandi kuis | Diumumkan pengawas saat ujian dimulai. |
| Batasi alamat IP | Misalnya subnet lab `192.168.10.0/24`. Siswa di luar jaringan itu tidak bisa mulai. |
| Pindah tab/jendela | Tidak dipantau, Catat saja, Catat dan beri peringatan, atau Kirim otomatis setelah batas (lihat **Batas pindah tab**). |

**Soal**

- Centang soal dari bank soal di bawah, lalu **Tambahkan soal terpilih**.
- **Tambah soal acak**: setiap siswa mendapat soal berbeda yang diambil acak dari satu kategori.
- **Bobot** mengatur nilai tiap soal di kuis ini.
- Setelah ada siswa yang mengerjakan, susunan soal **terkunci** agar nilai tetap adil. Periksa susunan soal sebelum kuis dibuka.

**Uji dulu.** Sebelum ujian, kerjakan kuis dengan akun siswa uji (minta ke admin): cek batas waktu, kata sandi, batas IP, dan tinjauan. Hapus attempt uji itu dari **Hasil**.

## 5. Hasil dan penilaian

**Hasil kuis** menampilkan semua attempt: status, durasi, nilai, dan jumlah **pindah tab**. Gunakan filter status atau cari nama siswa.

- **Tinjau**: melihat jawaban siswa soal per soal. Di setiap soal ada **Ubah nilai soal ini** untuk mengoreksi nilai otomatis (misalnya isian singkat yang ejaannya sedikit berbeda), lengkap dengan komentar.
- **Hapus**: menghapus satu attempt, misalnya agar siswa bisa mengulang karena gangguan teknis. Nilai akhirnya dihitung ulang.
- Hapus dan ubah nilai tercatat di jejak audit.

**Penilaian esai** menampilkan soal esai yang perlu dinilai. Pilih satu soal, lalu nilai semua jawaban siswa untuk soal itu di satu halaman: isi nilai dan komentar, lalu **Simpan semua nilai**. Nilai akhir siswa langsung diperbarui.

**Statistik kuis** menampilkan, per soal, **indeks kesukaran** (persentase rata-rata nilai) dan **daya beda** (seberapa baik soal membedakan siswa yang nilainya tinggi dan rendah). Soal dengan daya beda rendah atau negatif sebaiknya diperiksa: mungkin kunci jawabannya salah atau soalnya ambigu.

## 6. Buku nilai

Menu kelas → **Nilai** → **Buku nilai**: nilai akhir setiap siswa untuk setiap kuis, menurut metode nilai akhir kuis. Sel kosong berarti belum ada attempt yang selesai dinilai. Paket SCORM muncul sebagai kolom tambahan setelah kuis, berisi nilai tertinggi siswa (maks 100).

- **Unduh Excel (.xlsx)** atau **Unduh CSV** untuk diolah lebih lanjut atau diunggah ke aplikasi rapor.
- Klik judul kuis untuk membuka hasilnya, atau judul paket SCORM untuk membuka laporannya.

## 7. Hari ujian

**Sehari sebelumnya**
- [ ] Kuis sudah diuji dengan akun siswa uji, dan attempt uji sudah dihapus.
- [ ] **Dibuka/Ditutup**, **Batas waktu**, **Kata sandi kuis**, dan **Batasi alamat IP** sudah benar.
- [ ] **Tampilkan ke siswa** sudah dicentang (atau gunakan **Dibuka** agar kuis muncul tepat waktu).
- [ ] Tinjauan diatur agar jawaban benar **tidak** tampil sebelum kuis ditutup.
- [ ] Semua peserta ada di **Anggota**. Siswa yang belum pernah masuk sebaiknya mencoba masuk dan mengganti sandinya sebelum hari H.

**Saat ujian**
- Umumkan kata sandi kuis setelah semua siswa siap.
- Pantau **Hasil**: siswa yang sedang mengerjakan berstatus "Sedang dikerjakan".
- Bila koneksi siswa putus, jawabannya tetap tersimpan di perangkatnya dan terkirim otomatis saat tersambung lagi. Bila perangkat siswa mati, ia bisa masuk dari komputer lain dan **Lanjutkan mengerjakan**; jawaban yang sudah berstatus "Tersimpan" tidak hilang. Waktu tetap berjalan.
- Bila siswa lupa sandi, minta admin **Reset password**. Siswa masuk lagi lalu melanjutkan.
- Jangan mengubah susunan soal atau menghapus kuis selama ujian.

**Sesudahnya**
- Nilai esai di **Penilaian esai**.
- Periksa **Statistik kuis** untuk soal yang bermasalah, lalu koreksi nilainya lewat **Tinjau → Ubah nilai soal ini** bila perlu.
- Unduh buku nilai.
