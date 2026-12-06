<?php
declare(strict_types=1);

namespace Tests\Integration\Infra;

use App\Infra\Config;
use App\Infra\Storage\Storage;
use App\Infra\Storage\StorageFactory;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Response;

final class StorageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/lms-storage-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function storage(string $serve = 'xaccel'): Storage
    {
        return StorageFactory::create(Config::fromArray(['STORAGE_DRIVER' => 'local', 'STORAGE_PATH' => $this->root, 'STORAGE_SERVE' => $serve]));
    }

    public function test_put_read_exists_delete(): void
    {
        $s = $this->storage();
        $s->put('files/a.txt', 'halo');
        self::assertTrue($s->exists('files/a.txt'));
        self::assertSame('halo', $s->read('files/a.txt'));
        self::assertSame(4, $s->size('files/a.txt'));
        self::assertFileExists($this->root . '/files/a.txt', 'file tersimpan di root storage');
        $s->delete('files/a.txt');
        self::assertFalse($s->exists('files/a.txt'));
    }

    public function test_put_file_and_to_local_copy(): void
    {
        $s = $this->storage();
        $src = tempnam(sys_get_temp_dir(), 'src');
        file_put_contents($src, 'isi');
        $s->putFile('files/b.bin', $src);
        $local = $s->toLocal('files/b.bin');
        self::assertSame('isi', file_get_contents($local));
        unlink($local);
        unlink($src);
    }

    public function test_delete_directory_removes_everything_under_prefix(): void
    {
        $s = $this->storage();
        $s->put('html/abc/index.html', '<p>');
        $s->put('html/abc/img/x.png', 'x');
        $s->put('html/other/index.html', '<p>');
        $s->deleteDirectory('html/abc');
        self::assertFalse($s->exists('html/abc/img/x.png'));
        self::assertTrue($s->exists('html/other/index.html'));
    }

    public function test_new_key_is_random_and_dated(): void
    {
        $s = $this->storage();
        $a = $s->newKey('pdf');
        self::assertMatchesRegularExpression('#^files/\d{4}/\d{2}/[0-9a-f]{32}\.pdf$#', $a);
        self::assertNotSame($a, $s->newKey('pdf'));
        self::assertMatchesRegularExpression('#\.bin$#', $s->newKey('../../php'), 'ekstensi aneh diganti bin');
    }

    public function test_serve_xaccel_sets_internal_redirect_and_download_name(): void
    {
        $s = $this->storage('xaccel');
        $s->put('files/2026/12/abc.pdf', '%PDF-1.4');
        $r = $s->serve(new Response(), 'files/2026/12/abc.pdf', 'application/pdf', 'Materi Bab 1 – Ringkasan.pdf');
        self::assertSame('/_files/files/2026/12/abc.pdf', $r->getHeaderLine('X-Accel-Redirect'));
        self::assertSame('application/pdf', $r->getHeaderLine('Content-Type'));
        $cd = $r->getHeaderLine('Content-Disposition');
        self::assertStringStartsWith('attachment; filename="Materi Bab 1 - Ringkasan.pdf"', $cd);
        self::assertStringContainsString("filename*=UTF-8''Materi%20Bab%201%20%E2%80%93%20Ringkasan.pdf", $cd);
        self::assertSame('', (string) $r->getBody());
    }

    public function test_serve_inline_without_download_name(): void
    {
        $s = $this->storage('xaccel');
        $s->put('files/x.pdf', '%PDF');
        $r = $s->serve(new Response(), 'files/x.pdf', 'application/pdf', null, '/_konten/', ['X-Extra' => '1']);
        self::assertSame('/_konten/files/x.pdf', $r->getHeaderLine('X-Accel-Redirect'));
        self::assertSame('inline', $r->getHeaderLine('Content-Disposition'));
        self::assertSame('1', $r->getHeaderLine('X-Extra'));
    }

    public function test_xaccel_path_is_percent_encoded_per_segment(): void
    {
        // Nginx men-decode X-Accel-Redirect: "100%.txt" mentah akan rusak menjadi "100.txt".
        $s = $this->storage('xaccel');
        $s->put('html/abc/Paket Materi/100% ü.txt', 'x');
        $r = $s->serve(new Response(), 'html/abc/Paket Materi/100% ü.txt', 'text/plain', null, '/_konten/');
        self::assertSame('/_konten/html/abc/Paket%20Materi/100%25%20%C3%BC.txt', $r->getHeaderLine('X-Accel-Redirect'));
    }

    public function test_serve_php_mode_streams_body(): void
    {
        $s = $this->storage('php');
        $s->put('files/y.txt', 'isi file');
        $r = $s->serve(new Response(), 'files/y.txt', 'text/plain', 'y.txt');
        self::assertSame('isi file', (string) $r->getBody());
        self::assertFalse($r->hasHeader('X-Accel-Redirect'));
        self::assertSame('8', $r->getHeaderLine('Content-Length'));
        self::assertSame($this->root . '/files/y.txt', $r->getBody()->getMetadata('uri'), 'body dialirkan dari file, bukan disalin ke memori');
    }

    public function test_s3_driver_builds_without_network(): void
    {
        $s = StorageFactory::create(Config::fromArray([
            'STORAGE_DRIVER' => 's3', 'S3_BUCKET' => 'lms', 'S3_ENDPOINT' => 'http://minio:9000',
            'S3_REGION' => 'us-east-1', 'S3_KEY' => 'k', 'S3_SECRET' => 's',
        ]));
        self::assertSame('s3', $s->driver());
        $r = $s->serve(new Response(), 'files/z.pdf', 'application/pdf', 'z.pdf');
        self::assertSame(302, $r->getStatusCode());
        self::assertStringStartsWith('http://minio:9000/lms/files/z.pdf?', $r->getHeaderLine('Location'));
        self::assertStringContainsString('X-Amz-Signature=', $r->getHeaderLine('Location'));
    }
}
