<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\User\CsvReader;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private function fixture(string $name): string
    {
        return dirname(__DIR__) . '/fixtures/csv/' . $name;
    }

    public function test_reads_excel_indonesia_semicolon_with_bom(): void
    {
        $rows = iterator_to_array((new CsvReader())->rows($this->fixture('excel-id.csv')));
        self::assertSame([2, 4], array_keys($rows), 'baris kosong dilewati, nomor baris asli dipertahankan');
        self::assertSame('Siti Aminah', $rows[2]['nama']);
        self::assertSame('siti', $rows[2]['username'], 'header ber-BOM tetap terbaca sebagai "nama" dan kolom berikutnya benar');
        self::assertSame('MTK-X1;BIO-X1', $rows[2]['kelas'], 'nilai ber-quote yang berisi ; tetap utuh');
        self::assertSame('PakBudi', $rows[4]['username'], 'spasi di sekitar nilai dibuang');
        self::assertSame('', $rows[4]['rombel']);
    }

    public function test_reads_comma_separated(): void
    {
        $rows = iterator_to_array((new CsvReader())->rows($this->fixture('duplicate.csv')));
        self::assertCount(2, $rows);
        self::assertSame('dup', $rows[3]['username']);
    }

    public function test_converts_windows_1252_to_utf8(): void
    {
        $rows = iterator_to_array((new CsvReader())->rows($this->fixture('win1252.csv')));
        self::assertSame('José María', $rows[2]['nama']);
        self::assertSame('', $rows[2]['email'] ?? '', 'kolom yang tidak ada tidak memicu error');
    }

    public function test_missing_trailing_columns_become_empty_strings(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "nama,username,peran\nAni,ani\n");
        $rows = iterator_to_array((new CsvReader())->rows($f));
        self::assertSame('', $rows[2]['peran']);
        unlink($f);
    }

    public function test_header_only_yields_nothing(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "nama,username\n");
        self::assertSame([], iterator_to_array((new CsvReader())->rows($f)));
        unlink($f);
    }
}
