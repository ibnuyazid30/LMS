<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Material\ZipExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileFixtures as F;

final class ZipExtractorTest extends TestCase
{
    /** @var array<string,string> */
    private array $stored = [];

    protected function tearDown(): void
    {
        F::cleanup();
    }

    private function extract(string $zip): array
    {
        return (new ZipExtractor())->extract($zip, function (string $rel, string $tmp) {
            $this->stored[$rel] = (string) file_get_contents($tmp);
        });
    }

    public function test_extracts_package_with_index_at_root(): void
    {
        $r = $this->extract(F::zip(['index.html' => '<p>hai</p>', 'css/gaya.css' => 'p{}', 'img/' => '', '__MACOSX/._index.html' => 'x', '.DS_Store' => 'x']));
        self::assertSame('index.html', $r['entry']);
        self::assertSame(2, $r['files']);
        self::assertSame(['index.html' => '<p>hai</p>', 'css/gaya.css' => 'p{}'], $this->stored);
    }

    public function test_windows_backslashes_and_single_parent_folder(): void
    {
        $r = $this->extract(F::zip(['Paket Materi\\index.html' => '<p>', 'Paket Materi\\js\\app.js' => '1']));
        self::assertSame('Paket Materi/index.html', $r['entry']);
        self::assertArrayHasKey('Paket Materi/js/app.js', $this->stored);
    }

    public static function evil(): array
    {
        return [
            'traversal' => [['index.html' => '<p>', '../evil.html' => 'x'], 'tidak aman'],
            'absolute' => [['index.html' => '<p>', '/etc/evil.html' => 'x'], 'tidak aman'],
            'nested traversal' => [['index.html' => '<p>', 'a/../../x.html' => 'x'], 'tidak aman'],
            'drive letter' => [['index.html' => '<p>', 'C:/x.html' => 'x'], 'tidak aman'],
            'server script' => [['index.html' => '<p>', 'shell.php' => '<?php'], 'tidak diizinkan'],
            'htaccess' => [['index.html' => '<p>', '.htaccess' => 'x'], 'tidak diizinkan'],
            'no index' => [['halaman.html' => '<p>'], 'index.html'],
        ];
    }

    #[DataProvider('evil')]
    public function test_rejects_dangerous_archives_before_storing_anything(array $entries, string $message): void
    {
        try {
            $this->extract(F::zip($entries));
            self::fail('Seharusnya ditolak');
        } catch (\DomainException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame([], $this->stored, 'tidak ada file yang tersimpan');
    }

    public function test_rejects_symlink_entries(): void
    {
        $zip = F::zip(['index.html' => '<p>', 'link' => '/etc/passwd'], '.zip', function (\ZipArchive $z) {
            $z->setExternalAttributesName('link', \ZipArchive::OPSYS_UNIX, (0120777 << 16));
        });
        $this->expectExceptionMessage('symlink');
        $this->extract($zip);
    }

    public function test_rejects_too_many_entries(): void
    {
        $entries = ['index.html' => '<p>'];
        for ($i = 0; $i < 2001; $i++) {
            $entries["f/$i.txt"] = 'x';
        }
        $this->expectExceptionMessage('terlalu banyak file');
        $this->extract(F::zip($entries));
    }

    public function test_rejects_compression_bomb(): void
    {
        $this->expectExceptionMessage('rasio kompresi');
        $this->extract(F::zip(['index.html' => '<p>', 'nol.bin' => str_repeat("\0", 5 * 1024 * 1024)]));
    }

    public function test_rejects_total_size_over_limit(): void
    {
        $x = new ZipExtractor(maxTotalBytes: 1000);
        $this->expectExceptionMessage('terlalu besar');
        $x->extract(F::zip(['index.html' => random_bytes(600), 'b.bin' => random_bytes(600)]), fn () => null);
    }

    public function test_not_a_zip(): void
    {
        $this->expectException(\DomainException::class);
        $this->extract(F::pdf());
    }
}
