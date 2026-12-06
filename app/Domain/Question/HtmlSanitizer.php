<?php
declare(strict_types=1);

namespace App\Domain\Question;

/**
 * Sanitasi HTML teks soal/feedback dengan HTML Purifier (whitelist).
 * Mempertahankan @@PLUGINFILE@@ (URL relatif), gambar data:, tabel, sub/sup, dan style sederhana.
 */
final class HtmlSanitizer
{
    private ?\HTMLPurifier $purifier = null;

    public function __construct(private string $cacheDir)
    {
    }

    public function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        return $this->purifier()->purify($html);
    }

    private function purifier(): \HTMLPurifier
    {
        if ($this->purifier === null) {
            if (!is_dir($this->cacheDir)) {
                @mkdir($this->cacheDir, 0775, true);
            }
            $config = \HTMLPurifier_Config::createDefault();
            $config->set('Cache.SerializerPath', $this->cacheDir);
            $config->set('Core.Encoding', 'UTF-8');
            $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'data' => true]);
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            $config->set('HTML.Nofollow', true);
            $this->purifier = new \HTMLPurifier($config);
        }
        return $this->purifier;
    }
}
