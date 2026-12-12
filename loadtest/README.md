# Load test ujian serentak

Skenario: setiap siswa (`siswa0001` … `siswa1700`) login dalam rentang `RAMP` detik, membuka kelas
UJIAN-BERSAMA, memulai kuis 30 soal (6 halaman × 5 soal), lalu di setiap halaman:

1. membuka halaman, berpikir ± `THINK` detik,
2. autosave JSON berisi jawaban **draf** (seperti `attempt.js`, kadang dengan event pindah tab),
3. berpikir lagi, lalu pindah halaman lewat form berisi jawaban **final**.

Setelah halaman terakhir: ringkasan → kirim → tinjauan. 5% siswa salah ketik kata sandi sekali.
Jawaban dibuat deterministik (`lib.js` = `app/LoadTest/AnswerKey.php`), sehingga setelah run
`loadtest:verify` bisa membuktikan **tidak ada jawaban yang hilang** dan draf lama tidak menimpa jawaban final.

## Langkah

```bash
bin/console seed --siswa=1700          # sekali; membuat siswa dan kelas UJIAN-BERSAMA
bin/console worker &                   # wajib: menilai attempt setelah dikirim
bin/console loadtest:prepare           # → {"course_id":21,"quiz_id":8,...}; menghapus attempt lama kuis ini

# Pilihan A: k6 (disarankan, dari mesin LAIN agar CPU server tidak terpakai generator beban)
k6 run -e BASE_URL=https://lms.sekolah.sch.id -e COURSE_ID=21 -e QUIZ_ID=8 loadtest/exam.js

# Pilihan B: Node.js 18+ tanpa k6 (skenario & aturan jawaban sama)
BASE_URL=https://lms.sekolah.sch.id COURSE_ID=21 QUIZ_ID=8 OUT=hasil.json node loadtest/run-node.mjs

# Setelah selesai (tunggu worker selesai menilai, biasanya < 1 menit)
bin/console loadtest:verify --kuis=8   # kode keluar 0 = LULUS
```

Variabel: `VUS` (1700), `FIRST_USER` (1), `RAMP` (180), `THINK` (20), `PASSWORD` (siswa123).
Uji cepat: `VUS=5 RAMP=2 THINK=0.2`.

## Kriteria lulus

- p95 semua permintaan < 500 ms, error < 0,5% (threshold k6 / `thresholds` di keluaran Node),
- semua siswa terkirim (`exam_submitted` = VUS),
- `loadtest:verify`: `missing = wrong = in_progress = 0` dan `graded = submitted`.

Jangan jalankan di server produksi saat ada ujian sungguhan. Kuis "Ujian Beban (load test)" aman dihapus setelahnya.
Hasil dan tuning: lihat `docs/tuning.md` dan `loadtest/results/`.
