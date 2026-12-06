<?php
declare(strict_types=1);

namespace App\Domain\Question;

/** Mengubah teks soal (dengan format Moodle-nya) menjadi HTML siap tampil. */
final class TextFormatter
{
    public static function looksLikeHtml(string $text): bool
    {
        // Hanya tag HTML yang dikenal: "<baris>" atau "a <b dan c>" dari teks polos bukan HTML.
        return (bool) preg_match('#<(?:/?(?:p|br|div|span|b|i|u|s|em|strong|sub|sup|img|a|table|thead|tbody|tfoot|tr|td|th|caption'
            . '|ul|ol|li|dl|dt|dd|h[1-6]|pre|code|blockquote|hr|font|small|big|strike|center|tt|kbd|var|cite|q|abbr|del|ins|map|area)'
            . '(?:\s[^>]*)?/?|!--)>#i', $text);
    }

    /**
     * HTML dan moodle_auto_format yang berisi tag dianggap sudah disanitasi saat disimpan.
     * @param callable(string):string|null $fileUrl menerima nama file ter-decode (mis. "sub/a b.png")
     */
    public static function toHtml(string $text, string $format, ?callable $fileUrl = null): string
    {
        $html = match ($format) {
            'html' => $text,
            'moodle_auto_format' => self::looksLikeHtml($text) ? $text : nl2br(self::escape($text)),
            default => nl2br(self::escape($text)),
        };
        if ($fileUrl === null) {
            return $html;
        }
        return (string) preg_replace_callback(
            '#@@PLUGINFILE@@/([^"\'\s<>)]+)#',
            fn (array $m) => $fileUrl(rawurldecode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5))),
            $html
        );
    }

    private static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
