<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Question\TextFormatter;
use PHPUnit\Framework\TestCase;

final class TextFormatterTest extends TestCase
{
    public function test_html_is_kept_and_pluginfile_resolved(): void
    {
        $seen = [];
        $out = TextFormatter::toHtml('<p><img src="@@PLUGINFILE@@/sub/a%20b.png"></p>', 'html', function (string $f) use (&$seen) {
            $seen[] = $f;
            return '/f/' . implode('/', array_map('rawurlencode', explode('/', $f)));
        });
        self::assertSame(['sub/a b.png'], $seen, 'resolver menerima nama file ter-decode');
        self::assertSame('<p><img src="/f/sub/a%20b.png"></p>', $out);
    }

    public function test_plain_text_is_escaped(): void
    {
        self::assertSame("&lt;b&gt;x&lt;/b&gt; &amp;<br />\ny", TextFormatter::toHtml("<b>x</b> &\ny", 'plain_text'));
        self::assertSame('a<br />' . "\n" . 'b', TextFormatter::toHtml("a\nb", 'markdown'));
    }

    public function test_moodle_auto_format(): void
    {
        self::assertSame("baris 1<br />\nbaris &lt;2&gt;", TextFormatter::toHtml("baris 1\nbaris <2>", 'moodle_auto_format'));
        self::assertSame('<p>sudah html</p>', TextFormatter::toHtml('<p>sudah html</p>', 'moodle_auto_format'));
    }

    public function test_without_resolver_pluginfile_untouched(): void
    {
        self::assertSame('<img src="@@PLUGINFILE@@/x.png">', TextFormatter::toHtml('<img src="@@PLUGINFILE@@/x.png">', 'html'));
    }
}
