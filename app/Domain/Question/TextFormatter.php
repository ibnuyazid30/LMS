<?php
declare(strict_types=1);

namespace App\Domain\Question;

/** Mengubah teks soal (dengan format Moodle-nya) menjadi HTML siap tampil. */
final class TextFormatter
{
    public static function looksLikeHtml(string $text): bool
    {
        return (bool) preg_match('#<(?:[a-z][a-z0-9]*|/[a-z][a-z0-9]*|!--)[^>]*>#i', $text);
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
