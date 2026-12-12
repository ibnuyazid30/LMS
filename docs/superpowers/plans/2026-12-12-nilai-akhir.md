# Nilai akhir berbobot Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Buku nilai mendapat nilai akhir berbobot per siswa, KKM + keterangan Tuntas/Belum tuntas, kolom nilai manual (isi di tabel atau impor CSV/XLSX), dan semuanya ikut diekspor.

**Architecture:** Modul baru `app/Domain/Grade/` (pengaturan, kolom manual, impor, hitung nilai akhir murni). `App\Domain\Quiz\Gradebook` tetap menjadi satu-satunya perakit buku nilai (forCourse/forStudent/export) dan memakai modul itu. Halaman baru di bawah `/kelas/{id}/nilai/...`, semua lewat `CourseGuard::manage`.

**Tech Stack:** PHP 8.3, Slim 4, PostgreSQL 16, Twig, OpenSpout (XLSX baca/tulis), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-12-nilai-akhir-design.md`

## Global Constraints

- Skala tiap kolom: `nilai ÷ maks × 100`; nilai akhir dibulatkan 2 desimal.
- Bobot ≥ 0, ≤ 1000, boleh desimal; kolom tanpa bobot tersimpan = **1**; bobot 0 = tidak dihitung.
- Nilai kosong bawaan **dilewati**; pengaturan "Nilai kosong dihitung 0". Tidak ada kolom yang dihitung → nilai akhir kosong (–).
- KKM 0–100, bawaan **75**; ≥ KKM → `Tuntas`, selain itu `Belum tuntas`.
- Kolom manual: judul wajib ≤ 200 karakter; maks > 0, ≤ 1000, bawaan 100; nilai 0..maks.
- Impor: header `username`, `nilai` (tak peka huruf besar, kolom lain diabaikan); `;`/`,`, BOM, Windows-1252, desimal koma; sel kosong = tidak diubah; semua-atau-tidak-sama-sekali; maks **5.000** baris.
- Ekspor: setelah kolom SCORM → kolom manual "`<judul> (maks N)`" → "Nilai akhir" → "Keterangan (KKM N)".
- Siswa melihat kolom manual dan nilai akhir hanya bila "Tampilkan nilai akhir ke siswa" aktif (bawaan mati).
- Angka di UI berformat `number_format(2, ',', '.')`; teks UI bahasa Indonesia.
- Placeholder rute kolom manual: `{kid}` (`{cid}` sudah dipakai kategori/rombel).

## Review Focus

1. Kuis bermaks 10 (6,25 → 62,5) tercampur dengan kolom bermaks 100 — nilai akhir memakai skala 0–100, bukan angka mentah. Tes di Task 1.
2. Semua bobot 0, atau siswa tanpa nilai sama sekali → nilai akhir "–", bukan pembagian dengan nol / 500. Tes di Task 1.
3. File impor dari Excel Indonesia: pemisah `;`, desimal "85,5", BOM, header "Username"/"NILAI", dan XLSX dengan sel angka (float) maupun teks. Tes di Task 3.
4. Impor berisi username guru atau siswa kelas lain, atau nilai di atas maks → baris ditolak dan **tidak ada** nilai tersimpan. Tes di Task 3.
5. Menghapus kolom manual menghapus nilai dan bobotnya; kuis yang dihapus tidak meninggalkan kolom hantu di nilai akhir. Tes di Task 2.

---

### Task 1: Pengaturan, bobot, nilai akhir, ekspor

**Files:**
- Create: `migrations/0007_final_grades.sql`, `app/Domain/Grade/FinalGrade.php`, `app/Domain/Grade/GradeSettings.php`, `app/Http/Controllers/GradeSettingsController.php`, `templates/gradebook/settings.twig`, `tests/Unit/FinalGradeTest.php`, `tests/Integration/Grade/FinalGradeHttpTest.php`
- Modify: `app/Domain/Quiz/Gradebook.php`, `templates/gradebook/teacher.twig`, `config/routes.php`

**Interfaces:**
- Produces:
  - Migrasi `0007`: `grade_settings(course_id PK→courses cascade, kkm numeric NOT NULL DEFAULT 75 CHECK 0..100, empty_as_zero bool DEFAULT false, show_final bool DEFAULT false, updated_at)`; `grade_weights(course_id→courses cascade, item_type text CHECK IN ('quiz','scorm','manual'), item_id bigint, weight numeric NOT NULL CHECK (weight >= 0 AND weight <= 1000), PK(course_id,item_type,item_id))`; `manual_grade_items(id, course_id→courses cascade, title text, max_grade numeric CHECK (>0 AND <=1000), position int, created_at)`; `manual_grades(item_id→manual_grade_items cascade, user_id→users cascade, grade numeric NOT NULL CHECK (grade >= 0), updated_by→users SET NULL, updated_at, PK(item_id,user_id))`. (Tabel manual dibuat di sini agar migrasi satu file; dipakai Task 2.)
  - `FinalGrade::compute(list<array{pct:?float,weight:float}> $cols, bool $emptyAsZero): ?float`; `FinalGrade::remark(?float $final, float $kkm): string` → `'Tuntas'|'Belum tuntas'|''`.
  - `GradeSettings::get(int $courseId): array{kkm:float,empty_as_zero:bool,show_final:bool}` (bawaan bila belum ada baris); `save(int $courseId, array $s): void`; `weights(int $courseId): array<string,float>` dengan kunci `"quiz:12"`, `"scorm:5"`, `"manual:3"`; `saveWeights(int $courseId, array<string,float> $w): void` (hanya kunci kolom yang ada di kelas).
  - `Gradebook::forCourse()` menambah: `manuals: list{id,title,max_grade}` (Task 1: selalu `[]`), `columns: list{key,type,id,title,max_grade,weight,percent}` (urut kuis → SCORM → manual), `settings`, dan per baris `final:?float`, `remark:string`. Baris juga punya `manual: array<int,?float>`.
  - Rute: `GET|POST /kelas/{id}/nilai/pengaturan` → `GradeSettingsController::edit|update`.
- [ ] **Step 1: Tes unit (gagal)** `FinalGradeTest`:
  - `compute([[80,30],[90,20],[85,50]], false)` → `84.5`.
  - kolom kosong dilewati: `compute([[80,1],[null,1]], false)` → `80.0`; dihitung 0: `compute([[80,1],[null,1]], true)` → `40.0`.
  - semua bobot 0 → `null`; semua kosong dilewati → `null`; daftar kosong → `null`.
  - `remark(75.0, 75)` → `Tuntas`; `remark(74.99, 75)` → `Belum tuntas`; `remark(null, 75)` → `''`.
- [ ] **Step 2:** jalankan, FAIL (kelas belum ada). **Step 3:** implementasi `FinalGrade`; hijau.
- [ ] **Step 4: Tes integrasi (gagal)** `FinalGradeHttpTest` (pola `GradebookTest`: q1 maks 100 nilai 80,5; q2 maks 10 nilai 6,25):
  - `test_default_weights_average_normalized_scores`: buku nilai guru memuat "Nilai akhir", nilai akhir Andi `71,50` ((80,5+62,5)/2), Keterangan `Belum tuntas`; Budi (tanpa nilai) `–`.
  - `test_settings_save_weights_kkm_and_flags`: POST pengaturan `weights[quiz:q1]=3`, `weights[quiz:q2]=1`, `kkm=70`, `empty_as_zero=1` → 302; Andi = (80,5×3+62,5)/4 = `76,00` → `Tuntas`; Budi = `0,00` → `Belum tuntas`; halaman memuat `75%` dan `25%`.
  - `test_all_weights_zero_shows_dash`: semua bobot 0 → nilai akhir Andi `–`.
  - `test_settings_validation`: `kkm=101` → 422; bobot `-1` → 422; bobot `abc` → 422; tidak ada yang tersimpan.
  - `test_export_has_final_and_remark_columns`: CSV header diakhiri `Nilai akhir`, `Keterangan (KKM 75)`; baris Andi berisi `71.50`, `Belum tuntas`.
  - `test_student_cannot_open_settings`: 403.
  - `test_deleted_quiz_weight_is_ignored`: simpan bobot q2=5, hapus kuis q2 (DELETE baris kuis), nilai akhir Andi = `80,50`.
- [ ] **Step 5:** FAIL. **Step 6:** implementasi: migrasi; `GradeSettings`; `Gradebook::forCourse` menghitung `columns` (persen = bobot ÷ Σbobot × 100, dibulatkan 1 desimal, `–` bila Σ=0) dan `final/remark` lewat `FinalGrade`; ekspor CSV/XLSX menambah kolom; `teacher.twig` menampilkan bobot/persen di header, kolom Nilai akhir & Keterangan, tombol **Pengaturan nilai akhir**; halaman pengaturan (tabel kolom dengan input bobot `step="any" min=0 max=1000`, KKM, dua kotak centang). Input desimal koma diterima (`"2,5"` → 2.5).
- [ ] **Step 7:** `vendor/bin/phpunit` hijau (termasuk `GradebookTest` lama dan matriks otorisasi). Commit `Nilai akhir T1: bobot, KKM, nilai akhir, ekspor`.

### Task 2: Kolom nilai manual + tampilan siswa

**Files:**
- Create: `app/Domain/Grade/ManualGrades.php`, `app/Http/Controllers/ManualGradeController.php`, `templates/gradebook/manual.twig`, `templates/gradebook/manual_form.twig`, `tests/Integration/Grade/ManualGradeTest.php`
- Modify: `app/Domain/Quiz/Gradebook.php`, `templates/gradebook/teacher.twig`, `templates/gradebook/student.twig`, `app/Http/Controllers/GradebookController.php`, `config/routes.php`, `tests/Integration/Http/AuthorizationMatrixTest.php`

**Interfaces:**
- Consumes: tabel Task 1, `Gradebook::forCourse` kunci `manuals`/`manual`.
- Produces:
  - `ManualGrades::create(int $courseId, string $title, float $max): int`; `update(int $itemId, string $title, float $max): void` (DomainException daftar nama siswa bila ada nilai > maks baru); `delete(int $itemId): void` (juga hapus `grade_weights` 'manual'); `items(int $courseId): list{id,title,max_grade}`; `find(int $courseId, int $itemId): ?array`; `grades(int $itemId): array<int userId,float>`; `save(int $itemId, int $courseId, array<int userId, ?float> $grades, int $by): void` (null = hapus; hanya siswa kelas; validasi 0..maks, DomainException).
  - `ManualGrades::parseNumber(string $s): ?float` — `"85,5"`/`"85.5"`/`" 85 "` → float, `""` → null, selain angka → DomainException. Dipakai Task 3.
  - Rute: `GET|POST /kelas/{id}/nilai/kolom/baru`; `GET /kelas/{id}/nilai/kolom/{kid}` (tabel isian); `POST /kelas/{id}/nilai/kolom/{kid}` (simpan nilai); `GET|POST /kelas/{id}/nilai/kolom/{kid}/ubah`; `POST /kelas/{id}/nilai/kolom/{kid}/hapus`.
  - `Gradebook::forStudent` menambah item `type:'manual'` (hanya bila `show_final`), dan `GradebookController::index` siswa mengirim `final: ?array{grade:?float,remark:string,kkm:float}` (null bila `show_final` mati).
- [ ] **Step 1: Tes (gagal)** `ManualGradeTest`:
  - `test_create_column_fill_and_final_includes_it`: buat "Praktik" maks 50; isi Andi 40 → buku nilai memuat `Praktik`, `40,00`, dan nilai akhir Andi = (80,5+62,5+80)/3 = `74,33`.
  - `test_empty_input_deletes_grade_and_out_of_range_rejected`: isi 40 lalu kosongkan → baris hilang; isi 51 → 422 dan tidak tersimpan; `-1` → 422; `"45,5"` tersimpan 45.5.
  - `test_lowering_max_below_existing_grade_is_rejected`: Andi 40, ubah maks ke 30 → 422 memuat `Andi`.
  - `test_delete_column_removes_grades_and_weight`: setelah hapus, `manual_grades` dan `grade_weights` item itu 0 baris; buku nilai tidak memuat `Praktik`.
  - `test_grades_for_non_member_are_ignored_not_saved`: POST nilai untuk user id siswa kelas lain → tidak tersimpan.
  - `test_export_has_manual_column`: CSV memuat `Praktik (maks 50)` dan `40.00`.
  - `test_student_sees_manual_and_final_only_when_enabled`: mati → Nilai saya tidak memuat `Praktik`/`Nilai akhir`; nyalakan → memuat `Praktik`, `40,00`, `Nilai akhir`, `74,33`, `KKM 75`.
  - Matriks: `build()` membuat satu kolom manual dan mengembalikan `'kid' => …`.
- [ ] **Step 2:** FAIL. **Step 3:** implementasi. **Step 4:** suite hijau. Commit `Nilai akhir T2: kolom nilai manual`.

### Task 3: Impor dan templat kolom manual

**Files:**
- Create: `app/Domain/Grade/ManualGradeImporter.php`, `tests/Integration/Grade/ManualGradeImportTest.php`
- Modify: `app/Http/Controllers/ManualGradeController.php`, `templates/gradebook/manual.twig`, `config/routes.php`

**Interfaces:**
- Consumes: `ManualGrades::save`, `ManualGrades::parseNumber`, `App\Domain\User\CsvReader::rows`.
- Produces:
  - `ManualGradeImporter::import(int $courseId, int $itemId, string $path, string $clientName, int $by): array{saved:int, errors:list<string>}` — `.csv` lewat `CsvReader`, `.xlsx` lewat OpenSpout reader (sheet pertama, baris 1 = header); error berformat `"Baris N: …"`; bila ada error, `saved = 0` dan tidak ada yang tersimpan.
  - `ManualGradeImporter::template(int $courseId, int $itemId, string $format, $stream): void` — kolom `username,nama,nilai`, semua siswa kelas urut nama, nilai saat ini (titik desimal di CSV).
  - Rute: `POST /kelas/{id}/nilai/kolom/{kid}/impor`, `GET /kelas/{id}/nilai/kolom/{kid}/templat?format=csv|xlsx`. Impor dicatat di audit `gradebook.manual_import`.
- [ ] **Step 1: Tes (gagal)** `ManualGradeImportTest`:
  - `test_import_excel_style_csv`: BOM + `Username;Nama;NILAI` + `andi;Andi;85,5` + `budi;Budi;` → 302, Andi 85.5, Budi tidak berubah (tetap tanpa nilai), pesan `1 nilai diimpor`.
  - `test_import_xlsx_numeric_and_text_cells`: XLSX (ditulis OpenSpout di tes) `username|nilai` dengan sel float `40` dan sel teks `"35,5"` → tersimpan 40 dan 35.5.
  - `test_any_bad_row_saves_nothing`: baris benar + username guru + username siswa kelas lain + nilai `abc` + nilai di atas maks → 422; halaman memuat `Baris 3`, `Baris 4`, `Baris 5`, `Baris 6`; `manual_grades` 0 baris.
  - `test_missing_header_or_wrong_extension`: tanpa kolom `nilai` → 422 memuat `username` dan `nilai`; `.pdf` → 422; lebih dari 5.000 baris → 422.
  - `test_template_lists_students_with_current_grades`: CSV templat memuat header `username,nama,nilai` dan baris Andi dengan `40.00`; XLSX templat terbaca OpenSpout.
- [ ] **Step 2:** FAIL. **Step 3:** implementasi. **Step 4:** suite hijau. Commit `Nilai akhir T3: impor & templat kolom manual`.

### Task 4: Dokumentasi + uji di browser

**Files:** `docs/panduan-guru.md` (bagian Buku nilai), `docs/panduan-siswa.md` (Melihat hasil), `README.md` (Konsep → Kuis/Buku nilai).

- [ ] **Step 1:** Panduan guru: bobot & persentase, rumus singkat, nilai kosong dilewati / dihitung 0, KKM & keterangan, kolom manual (isi, impor templat, aturan sel kosong & semua-atau-tidak), ekspor, sakelar siswa. Panduan siswa: nilai akhir & kolom manual di Nilai saya bila guru mengizinkan. README.
- [ ] **Step 2:** E2E Playwright (scratchpad): guru membuat kolom manual, mengimpor CSV berpemisah `;`, mengatur bobot; buku nilai menampilkan nilai akhir; tangkapan layar untuk pengguna. Data uji dibersihkan.
- [ ] **Step 3:** `vendor/bin/phpunit` hijau. Commit `Nilai akhir T4: dokumentasi`.
