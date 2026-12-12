<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Question\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerTest extends TestCase
{
    private function clean(string $html): string
    {
        return (new HtmlSanitizer(sys_get_temp_dir() . '/lms-purifier-test'))->clean($html);
    }

    public function test_removes_dangerous_markup(): void
    {
        $out = $this->clean('<p onclick="x()">A</p><script>alert(1)</script><img src="a.png" onerror="alert(1)">'
            . '<a href="javascript:alert(1)">l</a><iframe src="https://evil"></iframe><style>body{}</style>');
        self::assertStringNotContainsString('script', $out);
        self::assertStringNotContainsString('onclick', $out);
        self::assertStringNotContainsString('onerror', $out);
        self::assertStringNotContainsString('javascript:', $out);
        self::assertStringNotContainsString('iframe', $out);
        self::assertStringNotContainsString('<style', $out);
        self::assertStringContainsString('<p>A</p>', $out);
    }

    public function test_keeps_pluginfile_images_tables_and_simple_styles(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
        $in = '<p style="color:red;text-align:center">Teks <sub>2</sub> <sup>3</sup> <strong>t</strong></p>'
            . '<img src="@@PLUGINFILE@@/gambar%20satu.png" alt="g" width="100">'
            . '<img src="' . $png . '" alt="d">'
            . '<table border="1"><tr><th>A</th><td>B</td></tr></table>'
            . '<a href="https://contoh.sch.id/x">tautan</a>';
        $out = $this->clean($in);
        self::assertStringContainsString('src="@@PLUGINFILE@@/gambar%20satu.png"', $out);
        self::assertStringContainsString($png, $out);
        self::assertStringContainsString('<table', $out);
        self::assertStringContainsString('<sub>2</sub>', $out);
        self::assertStringContainsString('color:#FF0000', $out);
        self::assertStringContainsString('href="https://contoh.sch.id/x"', $out);
    }

    public function test_keeps_tex_and_cloze_markers(): void
    {
        $out = $this->clean('<p>$$\frac{1}{2}$$ dan {1:SHORTANSWER:=Jakarta#Benar~*#Salah} {#1}</p>');
        self::assertStringContainsString('$$\frac{1}{2}$$', $out);
        self::assertStringContainsString('{1:SHORTANSWER:=Jakarta#Benar~*#Salah}', $out);
        self::assertStringContainsString('{#1}', $out);
    }
}
