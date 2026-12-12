<?php
declare(strict_types=1);

namespace Tests\Integration\Material;

use App\Domain\Material\ConversionTimeout;
use App\Domain\Material\DocumentConverter;
use App\Infra\Queue;
use App\Worker\Worker;
use Tests\Support\FileFixtures as F;
use Tests\Support\HttpTestCase;

final class FakeConverter implements DocumentConverter
{
    public int $calls = 0;

    /** @param \Closure(string,string):string|null $fn */
    public function __construct(public bool $available = true, public ?\Closure $fn = null)
    {
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function convert(string $inputPath, string $outDir): string
    {
        $this->calls++;
        if ($this->fn) {
            return ($this->fn)($inputPath, $outDir);
        }
        $out = $outDir . '/' . pathinfo($inputPath, PATHINFO_FILENAME) . '.pdf';
        copy(F::pdf(), $out);
        return $out;
    }
}

final class ConvertDocumentJobTest extends HttpTestCase
{
    private int $course;
    private int $section;
    private array $teacher;
    private FakeConverter $converter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = $this->db->insert('courses', ['code' => 'BIN', 'name' => 'B. Indonesia']);
        $this->section = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'Bab 1', 'position' => 0]);
        $this->teacher = $this->createUser('teacher');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher')", [$this->course, $this->teacher['id']]);
        $this->converter = new FakeConverter();
        $this->app->getContainer()->set(DocumentConverter::class, $this->converter);
    }

    protected function tearDown(): void
    {
        F::cleanup();
        parent::tearDown();
    }

    private function uploadDocx(): int
    {
        $this->actingAs($this->teacher);
        $r = $this->request('POST', "/kelas/{$this->course}/topik/{$this->section}/materi/baru",
            ['kind' => 'document', 'title' => 'Modul', 'visible' => '1'], [], ['file' => $this->uploaded(F::docx(), 'Modul Bab 1.docx')]);
        self::assertSame(302, $r->getStatusCode());
        return (int) $this->db->value('SELECT max(id) FROM materials');
    }

    private function worker(): Worker
    {
        $w = $this->app->getContainer()->get(Worker::class);
        $w->retryDelays = [0];
        return $w;
    }

    private function material(int $id): array
    {
        return $this->db->one('SELECT m.*, p.storage_key AS preview_key, p.mime AS preview_mime, p.original_name AS preview_name FROM materials m LEFT JOIN files p ON p.id = m.preview_file_id WHERE m.id = ?', [$id]);
    }

    public function test_successful_conversion_stores_pdf_preview(): void
    {
        $id = $this->uploadDocx();
        self::assertSame('pending', $this->material($id)['conversion_status']);
        self::assertTrue($this->worker()->runOnce(1));

        $m = $this->material($id);
        self::assertSame('done', $m['conversion_status']);
        self::assertSame('application/pdf', $m['preview_mime']);
        self::assertSame('Modul Bab 1.pdf', $m['preview_name']);
        self::assertStringStartsWith('%PDF-', $this->storage->read($m['preview_key']));
        self::assertNotSame((int) $m['file_id'], (int) $m['preview_file_id']);

        $page = $this->body($this->get("/kelas/{$this->course}/materi/$id"));
        self::assertStringContainsString('data-pdf-src=', $page);
        self::assertSame('/_files/' . $m['preview_key'], $this->get("/kelas/{$this->course}/materi/$id/pdf")->getHeaderLine('X-Accel-Redirect'));
    }

    public function test_unavailable_converter_marks_unavailable_but_download_works(): void
    {
        $this->converter->available = false;
        $id = $this->uploadDocx();
        $this->worker()->runOnce(1);
        self::assertSame('unavailable', $this->material($id)['conversion_status']);
        self::assertSame(0, $this->converter->calls);

        $page = $this->body($this->get("/kelas/{$this->course}/materi/$id"));
        self::assertStringContainsString('Pratinjau tidak tersedia', $page);
        self::assertStringNotContainsString('data-pdf-src', $page);
        self::assertSame(200, $this->get("/kelas/{$this->course}/materi/$id/unduh")->getStatusCode());
        self::assertSame(404, $this->get("/kelas/{$this->course}/materi/$id/pdf")->getStatusCode());
    }

    public function test_throwing_converter_fails_after_retries(): void
    {
        $this->converter->fn = fn () => throw new \RuntimeException('soffice crash');
        $id = $this->uploadDocx();
        $w = $this->worker();
        $w->runOnce(1);
        self::assertSame('pending', $this->material($id)['conversion_status'], 'masih dicoba ulang');
        $w->runOnce(1);
        $w->runOnce(1);
        self::assertSame(3, $this->converter->calls);
        self::assertSame('failed', $this->material($id)['conversion_status']);
        self::assertSame(1, $this->app->getContainer()->get(Queue::class)->stats()['dead']);
        self::assertStringContainsString('Pratinjau tidak tersedia', $this->body($this->get("/kelas/{$this->course}/materi/$id")));
    }

    public function test_timeout_fails_immediately_without_retry(): void
    {
        $this->converter->fn = fn () => throw new ConversionTimeout('Konversi melebihi 180 detik.');
        $id = $this->uploadDocx();
        $this->worker()->runOnce(1);
        self::assertSame('failed', $this->material($id)['conversion_status']);
        self::assertFalse($this->worker()->runOnce(1), 'tidak ada percobaan ulang');
        self::assertSame(1, $this->converter->calls);
    }

    public function test_non_pdf_output_is_rejected(): void
    {
        $this->converter->fn = function (string $in, string $out) {
            file_put_contents("$out/x.pdf", 'bukan pdf');
            return "$out/x.pdf";
        };
        $id = $this->uploadDocx();
        $this->worker()->runOnce(1);
        self::assertSame('failed', $this->material($id)['conversion_status']);
        self::assertNull($this->material($id)['preview_file_id']);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM files'), 'hanya file asli');
    }

    public function test_material_deleted_before_conversion_is_skipped(): void
    {
        $id = $this->uploadDocx();
        $this->post("/kelas/{$this->course}/materi/$id/hapus");
        self::assertTrue($this->worker()->runOnce(1));
        self::assertSame(0, $this->converter->calls);
        self::assertSame(0, $this->app->getContainer()->get(Queue::class)->stats()['dead']);
    }
}
