# Fase 3 — Bank Soal + Impor/Ekspor Moodle XML

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Guru mengelola bank soal per kelas (kategori bertingkat, 8 tipe soal Moodle, versi soal), dan bisa mengimpor/mengekspor Moodle XML secara robust (streaming, aman dari XXE, gambar base64, cloze, laporan per soal, round-trip).

**Architecture:** Representasi kanonik soal berupa array (`QuestionData`) yang dipakai bersama oleh form, DB, pembaca XML, dan penulis XML. Pembaca (`MoodleXmlReader`) dan penulis (`MoodleXmlWriter`) adalah kelas murni tanpa DB sehingga parser dites lengkap dengan fixture. `QuestionService` menyimpan soal sebagai `questions` + `question_versions` (setiap ubah = versi baru) + `question_files`. Impor berjalan sebagai job worker dengan laporan.

**Tech Stack:** XMLReader + DOM (LIBXML_NONET), XMLWriter, ezyang/htmlpurifier 4.x, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-06-lms-design.md` (§6 tabel question_*, §7, §8, §9)

## Global Constraints
- Ikuti Global Constraints Fase 1–2 (strict_types, prepared statements, CSRF, UI Indonesia, otorisasi via `CourseGuard::manage` untuk semua halaman bank soal).
- Tipe didukung: `multichoice` (tunggal/banyak), `truefalse`, `shortanswer`, `numerical`, `matching`, `essay`, `description`, `cloze` (multianswer). Tipe lain dilewati dengan alasan.
- Fraction disimpan sebagai desimal −1..1 (7 digit); di XML ditulis sebagai persen tanpa nol berlebih (`33.33333`, `-50`, `100`).
- XML: tolak DOCTYPE apa pun; tanpa `LIBXML_NOENT`/`LIBXML_DTDLOAD`; `LIBXML_NONET`; root wajib `<quiz>`; XML rusak → seluruh impor ditolak (pass validasi sebelum impor).
- Teks berformat `html` disanitasi HTML Purifier saat disimpan (impor dan form). Format lain (`moodle_auto_format`, `plain_text`, `markdown`) disimpan apa adanya dan di-escape saat dirender.
- File soal: `@@PLUGINFILE@@/<nama>` di teks; file disimpan di storage + `question_files(question_version_id, file_id, filearea, filename)`. Filearea: `questiontext`, `generalfeedback`, `answer:{i}`, `answerfeedback:{i}`, `subquestion:{i}`, `correctfeedback`, `partiallycorrectfeedback`, `incorrectfeedback`, `hint:{i}`, `graderinfo`, `responsetemplate`.
- File soal disajikan dengan `Content-Security-Policy: sandbox` + nosniff (SVG dari impor tidak boleh menjalankan skrip di origin LMS).
- Batas unggah XML = `UPLOAD_MAX_MB`.

## Review Focus
1. Ekspor Moodle 4.x asli (kategori `$course$/top/...`, "Default for ...") diimpor dua kali → kategori tidak terduplikasi, soal masuk ke kategori yang benar.
2. Teks soal dengan entitas HTML tanpa CDATA, CDATA biasa, dan elemen `<text>` kosong → teks terbaca utuh.
3. File XML besar (ribuan soal + gambar) → memori tetap kecil (streaming per `<question>`), diproses di worker, ada laporan.
4. Teks cloze berisi kurung kurawal biasa (LaTeX `\frac{1}{2}`) dan escape `\}` `\~` `\#` `\/` di jawaban → tidak salah urai, round-trip identik.
5. Guru kelas A mengakses kategori/soal/job/file kelas B lewat ID buatan → 403/404.

---

### Task 1: Skema, sanitasi HTML, kategori bertingkat
**Files:** Create `migrations/0003_questions.sql`, `app/Domain/Question/HtmlSanitizer.php`, `app/Domain/Question/TextFormatter.php`, `app/Domain/Question/CategoryRepository.php`; Modify `composer.json` (ezyang/htmlpurifier), `config/container.php`; Test `tests/Unit/HtmlSanitizerTest.php`, `tests/Unit/TextFormatterTest.php`, `tests/Integration/Question/CategoryRepositoryTest.php`.

**Interfaces (Produces):**
- Migrasi: `question_categories(id, course_id FK cascade, parent_id FK cascade NULL, name, info, info_format, idnumber, sort, created_at)`; `questions(id, category_id FK cascade, current_version_id, hidden, created_by, timestamps)`; `question_versions(id, question_id FK cascade, version, qtype CHECK, name, questiontext, questiontext_format, generalfeedback, generalfeedback_format, defaultgrade numeric(12,7), penalty numeric(12,7), idnumber, data jsonb, created_by, created_at, UNIQUE(question_id, version))`; `question_files(question_version_id FK cascade, file_id FK, filearea, filename, PK(question_version_id, filearea, filename))`. Index `questions(category_id)`, `question_categories(course_id, parent_id)`.
- `HtmlSanitizer::clean(string $html): string` — mempertahankan `@@PLUGINFILE@@/...` di `src`/`href`, `data:image/*`, tabel, sub/sup, style sederhana; membuang script, event handler, iframe, `javascript:`.
- `TextFormatter::toHtml(string $text, string $format, ?callable $fileUrl = null): string` — html: apa adanya; plain_text/markdown: escape + nl2br; moodle_auto_format: escape kecuali sudah mengandung tag lalu nl2br; `$fileUrl(string $filename): string` mengganti `@@PLUGINFILE@@/x`.
- `CategoryRepository`: `ensureDefault(int $courseId): int`, `tree(int $courseId): list<array{...,depth:int,count:int}>` (urutan pre-order), `findInCourse(int $courseId, int $id): ?array`, `create(int $courseId, ?int $parentId, string $name, string $info = ''): int`, `update(int $id, string $name, string $info, ?int $parentId)` (tolak siklus → `\DomainException`), `delete(int $id)` (soal & subkategori dipindah ke induk; kategori teratas terakhir tidak boleh dihapus), `findOrCreatePath(int $courseId, int $parentId, list<string> $segments): int`, `descendantIds(int $id): list<int>`.

- [ ] Tes sanitizer: `<script>`, `onerror=`, `<a href="javascript:">`, `<iframe>` dibuang; `<img src="@@PLUGINFILE@@/a%20b.png">`, `<img src="data:image/png;base64,...">`, `<table>`, `<sub>`, `style="color:red"` dipertahankan.
- [ ] Tes formatter: plain teks `<b>` di-escape; `@@PLUGINFILE@@/x.png` diganti resolver; moodle_auto_format baris baru → `<br>`.
- [ ] Tes kategori: default dibuat sekali; tree pre-order + depth + jumlah soal; pindah ke turunan sendiri → ditolak; hapus memindah isi ke induk; `findOrCreatePath` idempoten (dua kali → id sama).
- [ ] Implementasi → PASS → commit.

### Task 2: Tipe soal (data kanonik, form, validasi) + sintaks cloze
**Files:** Create `app/Domain/Question/QuestionTypes.php`, `app/Domain/Question/Type/{QuestionType,MultichoiceType,TruefalseType,ShortanswerType,NumericalType,MatchingType,EssayType,DescriptionType,ClozeType}.php`, `app/Domain/Question/ClozeSyntax.php`, `app/Domain/Question/Fraction.php`; Test `tests/Unit/ClozeSyntaxTest.php`, `tests/Unit/QuestionTypesTest.php`, `tests/Unit/FractionTest.php`.

**Interfaces:**
- Data kanonik soal: `array{qtype, name, questiontext, questiontextformat, generalfeedback, generalfeedbackformat, defaultgrade: float, penalty: float, hidden: bool, idnumber: string, data: array, files: list<array{area,name,content}>}`. Teks di dalam `data` berbentuk `array{text:string, format:string}`.
- `data` per tipe:
  - multichoice: `single, shuffleanswers, answernumbering, showstandardinstruction, correctfeedback, partiallycorrectfeedback, incorrectfeedback, shownumcorrect, answers: list<{text, fraction, feedback}>`
  - truefalse: `answers: [{text:'true',...},{text:'false',...}]` (fraction & feedback per jawaban)
  - shortanswer: `usecase, answers`
  - numerical: `answers: list<{text, fraction, feedback, tolerance}>, units: list<{unit, multiplier}>, unitgradingtype, unitpenalty, showunits, unitsleft`
  - matching: `shuffleanswers, correctfeedback, partiallycorrectfeedback, incorrectfeedback, shownumcorrect, subquestions: list<{text, answer}>` (text kosong = pengecoh)
  - essay: `responseformat, responserequired, responsefieldlines, minwordlimit, maxwordlimit, attachments, attachmentsrequired, maxbytes, filetypeslist, graderinfo, responsetemplate`
  - description: `[]`; cloze: `subquestions: list<{type: shortanswer|numerical|multichoice|multiresponse, weight:int, usecase:bool, layout:0|1|2, shuffle:bool, answers: list<{text, fraction, feedback, tolerance?}>}>` dengan teks soal berisi `{#1}`, `{#2}`, ...
  - Semua tipe boleh punya `hints: list<{text, format, shownumcorrect, clearwrong}>` dan `tags: list<string>`.
- `QuestionTypes::get(string $qtype): QuestionType`, `QuestionTypes::names(): array<string,string>` (label Indonesia).
- `QuestionType::fromForm(array $input): array` (data kanonik tanpa files), `validate(array $q): array<string,string>` (field → pesan), `defaults(): array`.
- `ClozeSyntax::parse(string $text): array{text:string, subquestions:list}` (ganti tiap `{w:TYPE:...}` menjadi `{#n}`), `ClozeSyntax::build(string $text, list $subquestions): string`. Kode tipe: SHORTANSWER|SA|MW, SHORTANSWER_C|SAC|MWC, NUMERICAL|NM, MULTICHOICE|MC, MULTICHOICE_V|MCV, MULTICHOICE_H|MCH, MULTIRESPONSE|MR, MULTIRESPONSE_H|MRH, dan varian acak `_S`/`MCS`, `_VS`/`MCVS`, `_HS`/`MCHS`, `MULTIRESPONSE_S`/`MRS`, `MULTIRESPONSE_HS`/`MRHS`. Jawaban: `=` (100%), `%n%` (n boleh desimal/negatif), `#feedback`, numerik `nilai:toleransi`, escape `\~ \} \# \/ \" \\`.
- `Fraction::fromPercent(string $p): float` (lempar `\DomainException` di luar −100..100), `Fraction::toPercent(float $f): string`, `Fraction::CHOICES` (daftar persen Moodle untuk form).

- [ ] Tes cloze: semua kode tipe (termasuk alias pendek dan varian acak); bobot default 1 dan `{3:SA:...}`; `%-33.33333%`; feedback `#`; numerik `3.14:0.01`; escape di jawaban; LaTeX `\frac{1}{2}` dan `{tidak cloze}` tidak disentuh; `build(parse(x)) == x` untuk teks kanonik; cloze tanpa subsoal → `parse` mengembalikan 0 subsoal.
- [ ] Tes tipe: fromForm+validate tiap tipe (contoh valid lolos; multichoice tunggal tanpa 100% ditolak; banyak jawaban total positif ≠ 100% ditolak; numerical jawaban bukan angka ditolak, koma desimal "3,14" diterima; matching < 2 pasangan ditolak; description defaultgrade dipaksa 0; cloze tanpa subsoal ditolak).
- [ ] Tes fraction: `33.33333` ↔ 0.3333333, `-50`, `100`, `0`, `150` ditolak.
- [ ] Implementasi → PASS → commit.

### Task 3: Pembaca Moodle XML (murni, streaming)
**Files:** Create `app/Domain/Question/Moodle/MoodleXmlReader.php`, `tests/fixtures/moodle/*.xml`; Test `tests/Unit/MoodleXmlReaderTest.php`.

**Interfaces:**
- `MoodleXmlReader::validate(string $path): void` — melempar `\DomainException` berpesan Indonesia (dengan nomor baris) untuk XML rusak, DOCTYPE, root bukan `quiz`.
- `MoodleXmlReader::read(string $path): \Generator<array>` — item `['kind'=>'category','path'=>list<string>,'info'=>string,'infoformat'=>string,'idnumber'=>string]`, `['kind'=>'question','index'=>int,'question'=>array(kanonik)]`, atau `['kind'=>'skipped','index'=>int,'qtype'=>string,'name'=>string,'reason'=>string]`.
- Path kategori: buang prefix `$course$`, `$system$`, `$module$`, `$cat1$`…`$catN$`, buang segmen awal `top`; `//` = garis miring literal.
- Fixture minimal: `multichoice.xml` (tunggal + banyak jawaban, fraction desimal & negatif), `truefalse.xml`, `shortanswer.xml`, `numerical.xml` (toleransi, unit, `*`), `matching.xml` (dengan pengecoh), `essay.xml`, `description.xml`, `cloze.xml`, `categories.xml`, `images.xml` (base64 di questiontext, jawaban, feedback, path subfolder), `unsupported.xml` (calculated, ddwtos, random), `legacy.xml` (tanpa format, shuffleanswers "1", entitas HTML tanpa CDATA, nama kosong), `moodle4-export.xml` (campuran realistis), `doctype.xml`, `billion-laughs.xml`, `not-quiz.xml`, `broken.xml`.

- [ ] Tes per fixture tipe: setiap field kanonik terbaca (nilai pasti, termasuk fraction 0.3333333 & −0.5, feedback, format, defaultgrade, penalty, hidden, idnumber, hints, tags).
- [ ] Tes kategori: `$course$/top/Bab 1/Sub//A` → `['Bab 1','Sub/A']`; `$system$`, `$cat1$`, `$module$` ditangani.
- [ ] Tes gambar: konten biner sama dengan base64 asli, area & nama benar (`sub/gambar.png`).
- [ ] Tes unsupported: item `skipped` dengan alasan menyebut tipe; legacy: teks utuh, nama kosong diambil dari teks soal (maks 50 karakter tanpa tag); multichoice tanpa jawaban → skipped dengan alasan.
- [ ] Tes keamanan: doctype & billion laughs → ditolak `validate` tanpa ekspansi; `not-quiz`, `broken` → ditolak dengan pesan (broken menyebut baris).
- [ ] Tes memori: XML sintetis 3.000 soal dibaca dengan kenaikan `memory_get_peak_usage` < 16 MB.
- [ ] Implementasi → PASS → commit.

### Task 4: Penulis Moodle XML + round-trip murni
**Files:** Create `app/Domain/Question/Moodle/MoodleXmlWriter.php`; Test `tests/Unit/MoodleXmlWriterTest.php`.

**Interfaces:**
- `MoodleXmlWriter::__construct($stream)`, `category(list<string> $path, string $info = '', string $infoformat = 'html', string $idnumber = '')` (ditulis `$course$/top/...`, `/` di nama → `//`), `question(array $q)`, `finish()`.
- Teks ditulis dalam CDATA (aman untuk `]]>`), file sebagai `<file name path encoding="base64">` di elemen pemiliknya, cloze ditulis kembali ke sintaks embedded.

- [ ] Tes: untuk setiap fixture tipe, `read → write → read` menghasilkan data kanonik identik (termasuk file dan kategori); teks berisi `]]>` selamat; output valid untuk `validate`; fraction ditulis `33.33333`/`-50`/`100`.
- [ ] Implementasi → PASS → commit.

### Task 5: Penyimpanan soal (versi, file), importer, eksporter, job
**Files:** Create `app/Domain/Question/QuestionRepository.php`, `app/Domain/Question/QuestionService.php`, `app/Domain/Question/Moodle/QuestionImporter.php`, `app/Domain/Question/Moodle/QuestionExporter.php`, `app/Jobs/ImportQuestionsJob.php`; Modify `config/jobs.php`, admin course delete; Test `tests/Integration/Question/QuestionServiceTest.php`, `tests/Integration/Question/ImportExportTest.php`.

**Interfaces:**
- `QuestionService::create(int $categoryId, array $q, int $userId): int` (question id; sanitasi teks html; simpan files), `update(int $questionId, array $q, int $userId, array $keepFiles = []): int` (versi baru; file versi lama yang ada di `$keepFiles` ikut dirujuk), `load(int $questionId, ?int $versionId = null): array` (kanonik + `id`, `version_id`, `version`, `category_id`, `files` tanpa konten tetapi dengan `file_id`), `move(int $courseId, list<int> $ids, int $categoryId)`, `delete(int $courseId, list<int> $ids)` (file storage tanpa rujukan ikut dihapus), `deleteForCourse(int $courseId)`.
- `QuestionRepository::paginate(int $courseId, array $filter{category_id, sub, q}, int $page): array{items,total,page,pages}`, `findInCourse(int $courseId, int $questionId): ?array`, `fileFor(int $versionId, string $area, string $filename): ?array{storage_key,mime}`.
- `QuestionImporter::import(string $path, int $courseId, int $categoryId, int $userId, ?callable $progress = null): array{total,imported,skipped,categories,items:list<{no,name,qtype,status,reason}>}` — kategori dari XML dibuat di bawah `$categoryId` lewat `findOrCreatePath`.
- `QuestionExporter::export(int $courseId, int $categoryId, bool $withSub, $stream, ?list<int> $questionIds = null): int` (jumlah soal).
- Job `import_questions` payload `{job_id, path, course_id, category_id}`; audit `import.questions`.

- [ ] Tes service: create → versi 1; update → versi 2, versi 1 tetap ada, current menunjuk versi 2; teks html berisi `<script>` disanitasi; file dipertahankan lewat `keepFiles`; delete menghapus file storage yang tak dirujuk; move ke kategori kelas lain → `\DomainException`.
- [ ] Tes impor-ekspor DB: `moodle4-export.xml` → laporan (jumlah imported/skipped sesuai); kategori bertingkat dibuat; impor dua kali → kategori tidak duplikat; ekspor kategori → impor ke kelas lain → data kanonik semua soal identik (termasuk gambar); job lewat worker menyimpan laporan & audit; XML rusak → job `failed` dengan pesan, tanpa soal tersimpan.
- [ ] Implementasi → PASS → commit.

### Task 6: Antarmuka bank soal
**Files:** Create `app/Http/Controllers/QuestionBankController.php`, `app/Http/Controllers/QuestionController.php`, `app/Http/Controllers/QuestionImportController.php`, templates `question/bank.twig`, `question/form.twig`, `question/types/_{multichoice,truefalse,shortanswer,numerical,matching,essay,description,cloze}.twig`, `question/preview.twig`, `question/import.twig`, `question/import_status.twig`, `question/_import_report.twig`; Modify `config/routes.php`, `templates/course/show.twig` (tombol Bank soal), `public/assets/app.css`; Test `tests/Integration/Question/QuestionBankHttpTest.php`.

**Routes (di bawah `/kelas/{id}`):** `GET /bank-soal` (`?kategori&sub&q&page`), `POST /bank-soal/kategori`, `POST /bank-soal/kategori/{cid}`, `POST /bank-soal/kategori/{cid}/hapus`, `GET|POST /bank-soal/soal/baru?tipe&kategori`, `GET /bank-soal/soal/{qid}`, `GET|POST /bank-soal/soal/{qid}/ubah`, `POST /bank-soal/soal/{qid}/hapus`, `POST /bank-soal/soal/pindah`, `POST /bank-soal/soal/hapus`, `GET /bank-soal/file/{vid}/{area}/{file:.+}`, `GET|POST /bank-soal/impor`, `GET /bank-soal/impor/{jid}`, `GET /bank-soal/ekspor?kategori&sub`.

- [ ] Tes: guru membuat soal tiap tipe lewat form → tersimpan & pratinjau menampilkan teks + kunci; form tidak valid → 422 dengan pesan; ubah → versi baru; tambah baris jawaban (`more=1`) merender ulang tanpa menyimpan; kategori CRUD; pindah & hapus massal; unggah XML → job → halaman status menampilkan laporan setelah worker jalan; ekspor mengunduh XML (`Content-Disposition` attachment, valid untuk reader); file gambar soal disajikan dengan CSP sandbox; siswa → 403; guru kelas lain → 403 untuk bank, soal, kategori, job, file; id soal kelas lain di URL kelas sendiri → 404; hapus kelas (admin) menghapus file soal.
- [ ] Implementasi → PASS → commit, push, README diperbarui.
