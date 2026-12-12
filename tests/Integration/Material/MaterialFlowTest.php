<?php
declare(strict_types=1);

namespace Tests\Integration\Material;

use App\Infra\Queue;
use Tests\Support\FileFixtures as F;
use Tests\Support\HttpTestCase;

final class MaterialFlowTest extends HttpTestCase
{
    private int $course;
    private int $section;
    private array $teacher;
    private array $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = $this->db->insert('courses', ['code' => 'MTK', 'name' => 'Matematika']);
        $this->section = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'Bab 1', 'position' => 0]);
        $this->teacher = $this->createUser('teacher');
        $this->student = $this->createUser('student');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher'), (?, ?, 'student')",
            [$this->course, $this->teacher['id'], $this->course, $this->student['id']]);
    }

    protected function tearDown(): void
    {
        F::cleanup();
        parent::tearDown();
    }

    private function upload(string $kind, string $path, string $name, array $extra = [], int $error = UPLOAD_ERR_OK)
    {
        $this->actingAs($this->teacher);
        return $this->request('POST', "/kelas/{$this->course}/topik/{$this->section}/materi/baru",
            array_merge(['kind' => $kind, 'title' => 'Materi uji', 'description' => '', 'visible' => '1'], $extra),
            [], ['file' => $this->uploaded($path, $name, $error)]);
    }

    private function lastMaterial(): array
    {
        return $this->db->one('SELECT m.*, f.storage_key, f.original_name, f.mime FROM materials m LEFT JOIN files f ON f.id = m.file_id ORDER BY m.id DESC LIMIT 1');
    }

    public function test_teacher_uploads_pdf_and_student_views_and_downloads(): void
    {
        $r = $this->upload('document', F::pdf(), 'Ringkasan Bab 1.pdf');
        self::assertSame(302, $r->getStatusCode());
        $m = $this->lastMaterial();
        self::assertSame('document', $m['kind']);
        self::assertSame((int) $m['file_id'], (int) $m['preview_file_id'], 'PDF dipratinjau langsung');
        self::assertTrue($this->storage->exists($m['storage_key']));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM course_items WHERE material_id = ? AND section_id = ?', [$m['id'], $this->section]));

        $this->actingAs($this->student);
        self::assertStringContainsString('Materi uji', $this->body($this->get("/kelas/{$this->course}")));
        $page = $this->body($this->get("/kelas/{$this->course}/materi/{$m['id']}"));
        self::assertStringContainsString('data-pdf-src="/kelas/' . $this->course . '/materi/' . $m['id'] . '/pdf"', $page);

        $dl = $this->get("/kelas/{$this->course}/materi/{$m['id']}/unduh");
        self::assertSame('/_files/' . $m['storage_key'], $dl->getHeaderLine('X-Accel-Redirect'));
        self::assertStringContainsString('filename="Ringkasan Bab 1.pdf"', $dl->getHeaderLine('Content-Disposition'));
        $pdf = $this->get("/kelas/{$this->course}/materi/{$m['id']}/pdf");
        self::assertSame('inline', $pdf->getHeaderLine('Content-Disposition'));
    }

    public function test_fake_docx_is_rejected_and_nothing_stored(): void
    {
        $r = $this->upload('document', F::exe(), 'tugas.docx');
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('Isi file tidak sesuai', $this->body($r));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM materials'));
        self::assertSame([], glob($this->storageRoot . '/files/*/*/*') ?: []);
    }

    public function test_php_upload_size_error_shows_friendly_message(): void
    {
        $r = $this->upload('document', F::pdf(), 'besar.pdf', [], UPLOAD_ERR_INI_SIZE);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('File terlalu besar', $this->body($r));
    }

    public function test_post_body_over_php_limit_returns_413_not_419(): void
    {
        $this->actingAs($this->teacher);
        $r = $this->request('POST', "/kelas/{$this->course}/topik/{$this->section}/materi/baru", ['_csrf' => ''], ['Content-Length' => (string) (100 * 1024 ** 3)]);
        self::assertSame(413, $r->getStatusCode());
    }

    public function test_docx_upload_queues_conversion(): void
    {
        $this->upload('document', F::docx(), 'Bab 2.docx');
        $m = $this->lastMaterial();
        self::assertSame('pending', $m['conversion_status']);
        self::assertNull($m['preview_file_id']);
        $job = $this->app->getContainer()->get(Queue::class)->reserve(1);
        self::assertSame('convert_document', $job['type']);
        self::assertSame((int) $m['id'], $job['payload']['material_id']);
    }

    public function test_student_of_other_course_gets_403_and_hidden_material_404(): void
    {
        $this->upload('document', F::pdf(), 'a.pdf', ['visible' => '']);
        $m = $this->lastMaterial();
        $this->actingAs($this->student);
        self::assertSame(404, $this->get("/kelas/{$this->course}/materi/{$m['id']}")->getStatusCode());
        self::assertSame(404, $this->get("/kelas/{$this->course}/materi/{$m['id']}/unduh")->getStatusCode());
        self::assertStringNotContainsString('Materi uji', $this->body($this->get("/kelas/{$this->course}")));

        $other = $this->createUser('student');
        $this->actingAs($other);
        self::assertSame(403, $this->get("/kelas/{$this->course}/materi/{$m['id']}/unduh")->getStatusCode());

        $this->actingAs($this->teacher);
        self::assertSame(200, $this->get("/kelas/{$this->course}/materi/{$m['id']}")->getStatusCode());
    }

    public function test_material_id_from_other_course_is_404(): void
    {
        $this->upload('document', F::pdf(), 'a.pdf');
        $m = $this->lastMaterial();
        $other = $this->db->insert('courses', ['code' => 'LAIN', 'name' => 'Lain']);
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'student')", [$other, $this->student['id']]);
        $this->actingAs($this->student);
        self::assertSame(404, $this->get("/kelas/$other/materi/{$m['id']}/unduh")->getStatusCode());
    }

    public function test_html_zip_is_served_sandboxed_via_token(): void
    {
        $zip = F::zip(['Paket\\index.html' => '<script src="app.js"></script>', 'Paket\\app.js' => 'console.log(1)']);
        self::assertSame(302, $this->upload('html', $zip, 'paket.zip')->getStatusCode());
        $m = $this->lastMaterial();
        self::assertSame('Paket/index.html', $m['html_entry']);

        $this->actingAs($this->student);
        $page = $this->body($this->get("/kelas/{$this->course}/materi/{$m['id']}"));
        self::assertMatchesRegularExpression('#<iframe[^>]+sandbox="allow-scripts allow-forms allow-popups allow-modals"#', $page);
        self::assertStringNotContainsString('allow-same-origin', $page);
        preg_match('#src="(/konten/[^"]+)"#', $page, $mm);
        $url = html_entity_decode($mm[1]);

        $r = $this->get($url);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('/_konten/' . $m['html_dir'] . '/Paket/index.html', $r->getHeaderLine('X-Accel-Redirect'));
        self::assertSame('sandbox allow-scripts allow-forms allow-popups allow-modals', $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('*', $r->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('text/html; charset=utf-8', $r->getHeaderLine('Content-Type'));

        $asset = $this->get(str_replace('index.html', 'app.js', $url));
        self::assertSame('text/javascript; charset=utf-8', $asset->getHeaderLine('Content-Type'));

        self::assertSame(404, $this->get(str_replace('index.html', '../../../.env', $url))->getStatusCode());
        self::assertSame(404, $this->get(str_replace('index.html', 'tidak-ada.js', $url))->getStatusCode());
        $tampered = preg_replace('#/konten/(\d+)/#', '/konten/' . (time() + 99999) . '/', $url);
        self::assertSame(403, $this->get($tampered)->getStatusCode());
    }

    public function test_single_html_file_upload(): void
    {
        $this->upload('html', F::temp('<!doctype html><h1>Hai</h1>'), 'halaman.html');
        $m = $this->lastMaterial();
        self::assertSame('index.html', $m['html_entry']);
        self::assertTrue($this->storage->exists($m['html_dir'] . '/index.html'));
    }

    public function test_scorm_package_upload_stores_version_and_launch(): void
    {
        $r = $this->upload('scorm', F::scorm('1.2'), 'paket-scorm.zip');
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $m = $this->lastMaterial();
        self::assertSame('scorm', $m['kind']);
        self::assertSame('1.2', $m['scorm_version']);
        self::assertSame('index_lms.html', $m['html_entry']);
        self::assertTrue($this->storage->exists($m['html_dir'] . '/index_lms.html'));
        self::assertTrue($this->storage->exists($m['html_dir'] . '/imsmanifest.xml'));
    }

    public function test_replacing_scorm_package_clears_student_tracks(): void
    {
        $this->upload('scorm', F::scorm('1.2'), 'paket.zip');
        $m = $this->lastMaterial();
        $this->db->exec("INSERT INTO scorm_tracks (material_id, user_id, status, best_grade) VALUES (?, ?, 'passed', 90)", [$m['id'], $this->student['id']]);
        $this->actingAs($this->teacher);
        $r = $this->request('POST', "/kelas/{$this->course}/materi/{$m['id']}/ubah",
            ['title' => 'Materi uji', 'description' => '', 'visible' => '1'], [], ['file' => $this->uploaded(F::scorm('2004'), 'baru.zip')]);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $after = $this->lastMaterial();
        self::assertSame('2004', $after['scorm_version']);
        self::assertNotSame($m['html_dir'], $after['html_dir']);
        self::assertFalse($this->storage->exists($m['html_dir'] . '/index_lms.html'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM scorm_tracks WHERE material_id = ?', [$m['id']]));
    }

    public function test_zip_without_manifest_as_scorm_is_rejected(): void
    {
        $r = $this->upload('scorm', F::zip(['index.html' => '<p>']), 'bukan-scorm.zip');
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('Paket SCORM harus berisi imsmanifest.xml.', $this->body($r));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM materials'));
    }

    public function test_zip_with_traversal_rejected(): void
    {
        $r = $this->upload('html', F::zip(['index.html' => '<p>', '../x.html' => 'x']), 'jahat.zip');
        self::assertSame(422, $r->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM materials'));
    }

    public function test_delete_material_removes_files(): void
    {
        $this->upload('document', F::pdf(), 'a.pdf');
        $m = $this->lastMaterial();
        $r = $this->post("/kelas/{$this->course}/materi/{$m['id']}/hapus");
        self::assertSame(302, $r->getStatusCode());
        self::assertFalse($this->storage->exists($m['storage_key']));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM materials'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM files'));
    }

    public function test_delete_section_removes_its_materials_and_files(): void
    {
        $this->upload('html', F::zip(['index.html' => '<p>']), 'p.zip');
        $m = $this->lastMaterial();
        $this->post("/kelas/{$this->course}/topik/{$this->section}/hapus");
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM materials'));
        self::assertFalse($this->storage->exists($m['html_dir'] . '/index.html'));
    }

    public function test_edit_material_metadata_and_visibility(): void
    {
        $this->upload('document', F::pdf(), 'a.pdf');
        $m = $this->lastMaterial();
        $r = $this->post("/kelas/{$this->course}/materi/{$m['id']}/ubah", ['title' => 'Judul Baru', 'description' => 'D']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('Judul Baru', $this->db->value('SELECT title FROM materials WHERE id = ?', [$m['id']]));
        self::assertFalse($this->db->value('SELECT visible FROM course_items WHERE material_id = ?', [$m['id']]));
    }

    public function test_reorder_items_across_sections(): void
    {
        $s2 = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'Bab 2', 'position' => 1]);
        $this->upload('document', F::pdf(), 'a.pdf', ['title' => 'A']);
        $this->upload('document', F::pdf(), 'b.pdf', ['title' => 'B']);
        $items = array_column($this->db->all('SELECT id FROM course_items ORDER BY id'), 'id');
        $r = $this->post("/kelas/{$this->course}/item/urutan", ['parent' => (string) $s2, 'ids' => [(string) $items[1], (string) $items[0]]]);
        self::assertSame(204, $r->getStatusCode());
        $rows = $this->db->all('SELECT id, section_id, position FROM course_items ORDER BY position');
        self::assertSame([[(int) $items[1], $s2, 0], [(int) $items[0], $s2, 1]], array_map(fn ($x) => [(int) $x['id'], (int) $x['section_id'], (int) $x['position']], $rows));
    }

    public function test_reorder_rejects_foreign_items_or_section(): void
    {
        $other = $this->db->insert('courses', ['code' => 'LAIN', 'name' => 'Lain']);
        $otherSection = $this->db->insert('sections', ['course_id' => $other, 'title' => 'X', 'position' => 0]);
        $this->upload('document', F::pdf(), 'a.pdf');
        $item = (int) $this->db->value('SELECT id FROM course_items');
        self::assertSame(422, $this->post("/kelas/{$this->course}/item/urutan", ['parent' => (string) $otherSection, 'ids' => [(string) $item]])->getStatusCode());
    }

    public function test_student_cannot_upload(): void
    {
        $this->actingAs($this->student);
        $r = $this->request('POST', "/kelas/{$this->course}/topik/{$this->section}/materi/baru", ['kind' => 'document', 'title' => 'x'], [], ['file' => $this->uploaded(F::pdf(), 'a.pdf')]);
        self::assertSame(403, $r->getStatusCode());
    }
}
