<?php
declare(strict_types=1);

namespace Tests\Integration\Material;

use App\Domain\Material\ConversionTimeout;
use App\Domain\Material\LibreOfficeConverter;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileFixtures as F;

final class LibreOfficeConverterTest extends TestCase
{
    private string $out;

    protected function setUp(): void
    {
        $this->out = sys_get_temp_dir() . '/lo-out-' . bin2hex(random_bytes(4));
        mkdir($this->out);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->out));
        F::cleanup();
    }

    public function test_missing_binary_is_unavailable(): void
    {
        self::assertFalse((new LibreOfficeConverter('soffice-tidak-ada-' . bin2hex(random_bytes(3))))->available());
        self::assertFalse((new LibreOfficeConverter('/tidak/ada/soffice'))->available());
    }

    public function test_real_docx_to_pdf(): void
    {
        $lo = new LibreOfficeConverter();
        if (!$lo->available()) {
            self::markTestSkipped('LibreOffice (soffice) tidak terpasang.');
        }
        $in = $this->out . '/Bab 1.docx';
        copy(F::docx('Persamaan linear satu variabel'), $in);
        $pdf = $lo->convert($in, $this->out);
        self::assertSame($this->out . '/Bab 1.pdf', $pdf);
        self::assertStringStartsWith('%PDF-', (string) file_get_contents($pdf, false, null, 0, 5));
    }

    public function test_timeout_kills_whole_process_group(): void
    {
        $marker = 'lo-timeout-' . bin2hex(random_bytes(4));
        $script = F::temp("#!/bin/sh\nsleep 30 &\nexec sleep 31 # $marker\n", '.sh');
        chmod($script, 0755);
        $t = microtime(true);
        try {
            (new LibreOfficeConverter($script, 1))->convert(F::docx(), $this->out);
            self::fail('Harus timeout');
        } catch (ConversionTimeout $e) {
            self::assertStringContainsString('1 detik', $e->getMessage());
        }
        self::assertLessThan(5, microtime(true) - $t);
        usleep(200_000);
        $name = basename($script);
        exec('pgrep -f ' . escapeshellarg('[' . $name[0] . ']' . substr($name, 1)), $left); // [x] agar shell pgrep sendiri tidak cocok
        exec('pgrep -x sleep -a 2>/dev/null | grep -E "sleep 3[01]$"', $sleeps);
        self::assertSame([], $left, 'proses konverter dibunuh');
        self::assertSame([], $sleeps, 'proses anak ikut dibunuh');
    }

    public function test_failed_conversion_throws_with_stderr(): void
    {
        $script = F::temp("#!/bin/sh\necho 'Error: source file could not be loaded' >&2\nexit 1\n", '.sh');
        chmod($script, 0755);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('source file could not be loaded');
        (new LibreOfficeConverter($script, 10))->convert(F::docx(), $this->out);
    }
}
