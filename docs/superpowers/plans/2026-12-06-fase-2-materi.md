# Fase 2 — Materi Pembelajaran (HTML/ZIP, PPT, DOC, PDF)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Guru mengunggah materi ke topik kelas. HTML/ZIP ditampilkan di iframe ber-sandbox dari `/konten/`. PPT/DOC dikonversi ke PDF oleh worker (jika LibreOffice tersedia) dan dipratinjau dengan PDF.js. Semua file diunduh lewat cek hak akses + X-Accel-Redirect.

**Architecture:** `App\Infra\Storage\Storage` membungkus Flysystem (driver `local` atau `s3`) dan tahu cara menyajikan file (X-Accel / presigned redirect / stream PHP). Validasi unggahan dan ekstraksi ZIP adalah kelas murni yang dites terpisah. Item kelas (`course_items`) mengurutkan materi (dan kuis di Fase 4) di dalam topik.

**Tech Stack:** league/flysystem 3 (+ local, async-aws-s3), ZipArchive, finfo, LibreOffice headless, PDF.js 4.10 (prebuilt, tanpa build).

**Spec:** `docs/superpowers/specs/2026-12-06-lms-design.md` (§5.2, §5.3)

## Global Constraints
- Ikuti Global Constraints Fase 1 (strict_types, prepared statements, CSRF, UI Indonesia, otorisasi via `CourseGuard`).
- File disimpan dengan nama acak di luar web root: kunci `files/YYYY/MM/<32 hex>`; paket HTML di `html/<32 hex>/...`.
- Tipe dokumen yang diizinkan: pdf, doc, docx, ppt, pptx, odt, odp. Batas ukuran `UPLOAD_MAX_MB` (default 50).
- Paket ZIP: maks 2.000 entri, maks 200 MB setelah ekstrak, rasio kompresi per entri maks 100×, tanpa symlink, tanpa path absolut/`..`, tanpa ekstensi server (`php phtml phar cgi pl py sh htaccess`).
- Respons `/konten/` wajib: `Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups allow-modals`, `X-Content-Type-Options: nosniff`, `Access-Control-Allow-Origin: *`, tanpa session.
- Iframe: `sandbox="allow-scripts allow-forms allow-popups allow-modals"` (tanpa `allow-same-origin`).
- Token konten: `/konten/{exp}/{sig}/{dir}/{path}`, `sig = base64url(hmac_sha256(APP_KEY, "{dir}|{exp}"))[0..32]`, berlaku 6 jam.

## Review Focus
1. File `.docx` palsu (EXE/PNG di-rename) → ditolak dengan pesan jelas, tidak tersimpan.
2. ZIP dari Windows (path pakai `\`, satu folder induk) → tetap ditemukan `index.html`.
3. Unggahan melebihi `upload_max_filesize` PHP → pesan "File terlalu besar", bukan 500.
4. Siswa membuka URL materi tersembunyi atau milik kelas lain → 404/403, termasuk URL unduhan.
5. LibreOffice tidak ada / konversi timeout → status "pratinjau tidak tersedia", unduhan tetap jalan.

---

### Task 1: Storage + skema materi
**Files:** Create `app/Infra/Storage/Storage.php`, `app/Infra/Storage/StorageFactory.php`, `migrations/0002_materials.sql`; Modify `config/container.php`, `.env.example`, `deploy/nginx/dev.conf`; Test `tests/Integration/Infra/StorageTest.php`.

**Interfaces (Produces):**
- `Storage::put(string $key, string $contents)`, `putFile(string $key, string $localPath)`, `putStream(string $key, $stream)`, `read(string $key): string`, `toLocal(string $key): string` (path sementara, caller menghapus), `delete(string $key)`, `deleteDirectory(string $prefix)`, `exists(string $key): bool`, `size(string $key): int`.
- `Storage::serve(ResponseInterface $r, string $key, string $mime, ?string $downloadName, string $internalPrefix = '/_files/', array $headers = []): ResponseInterface` — mode `STORAGE_SERVE=xaccel|php` untuk driver local; driver s3 → 302 ke `temporaryUrl` 10 menit.
- `Storage::newKey(string $ext): string` → `files/2026/12/<hex>.<ext>`.
- Migrasi: `files(id, storage_key unique, sha256, mime, size, original_name, created_by, created_at)`, `materials(id, course_id, title, description, kind{html,document}, file_id, preview_file_id, html_dir, html_entry, conversion_status{none,pending,done,failed,unavailable}, created_by, timestamps)`, `course_items(id, course_id, section_id, kind{material,quiz}, material_id, quiz_id, position, visible, created_at)` + index `(section_id, position)`, `(course_id)`.

- [ ] Tes: put/read/exists/delete; deleteDirectory menghapus semua di bawah prefix; `serve` mode xaccel → header `X-Accel-Redirect: /_files/<key>`, `Content-Type`, `Content-Disposition: attachment; filename*=UTF-8''...`; mode php → body berisi file; factory s3 membangun adapter tanpa koneksi.
- [ ] Implementasi → PASS → commit.

### Task 2: Validasi unggahan & ekstraksi ZIP
**Files:** Create `app/Domain/Material/UploadValidator.php`, `app/Domain/Material/ZipExtractor.php`, `tests/Support/FileFixtures.php`; Test `tests/Unit/UploadValidatorTest.php`, `tests/Unit/ZipExtractorTest.php`.

**Interfaces:**
- `UploadValidator::document(string $path, string $clientName, int $maxBytes): array{ext:string,mime:string}` — lempar `\DomainException` dengan pesan Indonesia. Aturan: pdf = magic `%PDF-`; doc/ppt = OLE magic `D0CF11E0A1B11AE1`; docx/pptx/odt/odp = ZIP valid dengan `[Content_Types].xml`+`word/document.xml` / `ppt/presentation.xml` atau `mimetype` = `application/vnd.oasis.opendocument.text|presentation`.
- `UploadValidator::htmlPackage(string $path, string $clientName, int $maxBytes): string` → `'html'|'zip'`.
- `ZipExtractor::extract(string $zipPath, callable $store /* (string $relPath, string $tmpFile): void */): array{entry:string,files:int,bytes:int}` — validasi semua entri SEBELUM menyimpan apa pun.

- [ ] Tes validator: pdf/docx/pptx/doc/odt asli lolos; PNG ber-ekstensi .pdf, EXE ber-ekstensi .docx, ZIP biasa ber-ekstensi .docx → ditolak; ekstensi tak didukung (.exe) → ditolak; melebihi batas → "File terlalu besar".
- [ ] Tes extractor: `../evil.html`, `/abs.html`, `a/../../x.html`, symlink, `shell.php`, >2000 entri, bom rasio tinggi → ditolak dan `$store` tidak pernah dipanggil; `paket\\index.html` (backslash, satu folder induk) → entry `paket/index.html`; tanpa index.html → ditolak.
- [ ] Implementasi → PASS → commit.

### Task 3: Unggah, lihat, unduh, hapus materi + urutan item
**Files:** Create `app/Domain/Material/MaterialService.php`, `app/Domain/Material/MaterialRepository.php`, `app/Domain/Material/ContentToken.php`, `app/Http/Controllers/MaterialController.php`, `app/Http/Controllers/ContentController.php`, `app/Http/Controllers/CourseItemController.php`, templates `material/form.twig`, `material/show.twig`, partial item di `course/show.twig`, `public/assets/pdf-viewer.js`; Modify `config/routes.php`, `SectionRepository::delete`, admin course delete; Test `tests/Integration/Material/MaterialFlowTest.php`, `tests/Unit/ContentTokenTest.php`.

**Interfaces:**
- `ContentToken::url(string $dir, string $entry, int $ttl = 21600): string`, `ContentToken::verify(string $dir, int $exp, string $sig): bool`.
- `MaterialService::createDocument(int $courseId, int $sectionId, array $meta, UploadedFileInterface $file, int $userId): int`, `createHtml(...)`, `replaceFile(...)`, `delete(int $materialId)`, `deleteForCourse(int $courseId)`, `deleteForSection(int $sectionId)`.
- Routes: `GET|POST /kelas/{id}/topik/{sid}/materi/baru`, `GET /kelas/{id}/materi/{mid}`, `GET|POST /kelas/{id}/materi/{mid}/ubah`, `POST /kelas/{id}/materi/{mid}/hapus`, `GET /kelas/{id}/materi/{mid}/unduh`, `GET /kelas/{id}/materi/{mid}/pdf`, `GET /konten/{exp}/{sig}/{dir}/{path:.+}`, `POST /kelas/{id}/item/urutan` (ids[], parent=section id).
- Konten nginx: location internal `/_konten/` → `storage/app/html/` dengan header sandbox.

- [ ] Tes: guru unggah PDF → item di topik; siswa lihat halaman (viewer PDF) & unduh (X-Accel, nama asli); siswa kelas lain 403; materi tersembunyi 404 bagi siswa (halaman+unduh); unggah ZIP HTML → halaman memuat iframe sandbox tanpa allow-same-origin; `/konten/...` token valid → X-Accel `/_konten/...` + header CSP sandbox + ACAO; token kedaluwarsa/salah → 403; path `..` → 404; hapus materi menghapus file storage; hapus topik menghapus materinya; reorder lintas topik menyimpan section & posisi; id item kelas lain → 422; unggahan error INI_SIZE → 413 "File terlalu besar".
- [ ] Implementasi → PASS → commit.

### Task 4: Konversi dokumen ke PDF (worker)
**Files:** Create `app/Domain/Material/DocumentConverter.php` (interface), `LibreOfficeConverter.php`, `app/Jobs/ConvertDocumentJob.php`; Modify `config/jobs.php`, container; Test `tests/Integration/Material/ConvertDocumentJobTest.php`, `tests/Integration/Material/LibreOfficeConverterTest.php` (skip jika `soffice` tak ada).

**Interfaces:**
- `DocumentConverter::available(): bool`, `convert(string $inputPath, string $outDir): string` (path PDF; lempar exception jika gagal/timeout).
- `LibreOfficeConverter(string $binary = 'soffice', int $timeoutSec = 180)` — profil LibreOffice per proses di dir sementara, proses dibunuh jika timeout.
- Job `convert_document` payload `{material_id}` → set `conversion_status` done/failed/unavailable dan `preview_file_id`.

- [ ] Tes: unggah docx → status `pending` + job di antrean; job dengan konverter palsu → PDF tersimpan, status `done`, halaman menampilkan viewer; konverter `available()=false` → `unavailable`; konverter melempar → setelah percobaan habis `failed`; konversi LibreOffice nyata docx→pdf menghasilkan file `%PDF-`.
- [ ] Implementasi → PASS → commit, push, README diperbarui.
