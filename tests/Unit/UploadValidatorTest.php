<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Material\UploadValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileFixtures as F;

final class UploadValidatorTest extends TestCase
{
    private const MAX = 5 * 1024 * 1024;

    protected function tearDown(): void
    {
        F::cleanup();
    }

    public static function validDocs(): array
    {
        return [
            'pdf' => ['pdf', 'Materi.pdf', 'application/pdf'],
            'docx' => ['docx', 'Materi.DOCX', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'pptx' => ['pptx', 'Slide.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'doc' => ['doc', 'Lama.doc', 'application/msword'],
            'ppt' => ['ppt', 'Lama.ppt', 'application/vnd.ms-powerpoint'],
            'odt' => ['odt', 'Libre.odt', 'application/vnd.oasis.opendocument.text'],
        ];
    }

    #[DataProvider('validDocs')]
    public function test_accepts_real_documents(string $kind, string $name, string $mime): void
    {
        $path = match ($kind) {
            'pdf' => F::pdf(), 'docx' => F::docx(), 'pptx' => F::pptx(), 'odt' => F::odt(),
            'doc' => F::ole('.doc'), 'ppt' => F::ole('.ppt'),
        };
        $r = UploadValidator::document($path, $name, self::MAX);
        self::assertSame(['ext' => $kind, 'mime' => $mime], $r);
    }

    public static function fakes(): array
    {
        return [
            'png renamed pdf' => ['png', 'tugas.pdf'],
            'exe renamed docx' => ['exe', 'tugas.docx'],
            'plain zip renamed docx' => ['zip', 'tugas.docx'],
            'docx renamed pptx' => ['docx', 'slide.pptx'],
            'exe' => ['exe', 'virus.exe'],
            'no extension' => ['pdf', 'materi'],
        ];
    }

    #[DataProvider('fakes')]
    public function test_rejects_fake_or_unsupported_files(string $kind, string $name): void
    {
        $path = match ($kind) {
            'png' => F::png(), 'exe' => F::exe(), 'zip' => F::zip(['a.txt' => 'x']), 'docx' => F::docx(), 'pdf' => F::pdf(),
        };
        $this->expectException(\DomainException::class);
        UploadValidator::document($path, $name, self::MAX);
    }

    public function test_size_limit_message(): void
    {
        $this->expectExceptionMessage('File terlalu besar (maksimal 1 MB).');
        UploadValidator::document(F::temp('%PDF-' . str_repeat('x', 1024 * 1024 + 10)), 'besar.pdf', 1024 * 1024);
    }

    public function test_fake_pdf_message_is_clear(): void
    {
        $this->expectExceptionMessage('Isi file tidak sesuai dengan ekstensi .pdf');
        UploadValidator::document(F::png(), 'x.pdf', self::MAX);
    }

    public function test_html_package_kinds(): void
    {
        self::assertSame('html', UploadValidator::htmlPackage(F::temp('<!doctype html><p>hai</p>'), 'materi.html', self::MAX));
        self::assertSame('html', UploadValidator::htmlPackage(F::temp('<p>hai</p>'), 'materi.htm', self::MAX));
        self::assertSame('zip', UploadValidator::htmlPackage(F::zip(['index.html' => '<p>']), 'paket.zip', self::MAX));
    }

    public function test_html_package_rejects_binary_or_wrong_type(): void
    {
        foreach ([[F::png(), 'a.html'], [F::pdf(), 'a.zip'], [F::temp('<p>'), 'a.php']] as [$path, $name]) {
            try {
                UploadValidator::htmlPackage($path, $name, self::MAX);
                self::fail("$name seharusnya ditolak");
            } catch (\DomainException) {
                self::assertTrue(true);
            }
        }
    }
}
