<?php
declare(strict_types=1);

namespace Tests\Support;

/** Membuat file contoh di direktori sementara untuk tes unggahan. */
final class FileFixtures
{
    /** @var list<string> */
    private static array $created = [];

    public static function temp(string $content, string $suffix = ''): string
    {
        $path = sys_get_temp_dir() . '/lmsfx-' . bin2hex(random_bytes(6)) . $suffix;
        file_put_contents($path, $content);
        self::$created[] = $path;
        return $path;
    }

    public static function cleanup(): void
    {
        foreach (self::$created as $p) {
            @unlink($p);
        }
        self::$created = [];
    }

    public static function pdf(): string
    {
        $objs = [
            "<< /Type /Catalog /Pages 2 0 R >>",
            "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
            null,
            "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        ];
        $stream = "BT /F1 12 Tf 20 100 Td (Halo LMS) Tj ET";
        $objs[3] = "<< /Length " . strlen($stream) . " >>\nstream\n$stream\nendstream";
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n$o\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        $out .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return self::temp($out, '.pdf');
    }

    /** @param array<string,string> $entries */
    public static function zip(array $entries, string $suffix = '.zip', ?callable $tweak = null): string
    {
        $path = sys_get_temp_dir() . '/lmsfx-' . bin2hex(random_bytes(6)) . $suffix;
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if ($tweak) {
            $tweak($zip);
        }
        $zip->close();
        self::$created[] = $path;
        return $path;
    }

    public static function docx(string $text = 'Halo dari dokumen Word'): string
    {
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                . '<w:body><w:p><w:r><w:t>' . htmlspecialchars($text) . '</w:t></w:r></w:p></w:body></w:document>',
        ], '.docx');
    }

    public static function pptx(): string
    {
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'ppt/presentation.xml' => '<?xml version="1.0"?><p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>',
        ], '.pptx');
    }

    public static function odt(): string
    {
        return self::zip(['mimetype' => 'application/vnd.oasis.opendocument.text', 'content.xml' => '<x/>'], '.odt');
    }

    public static function ole(string $suffix = '.doc'): string
    {
        return self::temp("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 512), $suffix);
    }

    public static function png(string $suffix = '.png'): string
    {
        return self::temp("\x89PNG\r\n\x1a\n" . str_repeat("\0", 64), $suffix);
    }

    public static function exe(string $suffix = '.exe'): string
    {
        return self::temp('MZ' . str_repeat("\x90", 256), $suffix);
    }

    /** imsmanifest.xml minimal: satu SCO (atau $resources bila diberikan sebagai XML mentah). */
    public static function scormManifest(string $version = '1.2', string $href = 'index_lms.html', ?string $organization = null, ?string $resources = null): string
    {
        $schema = $version === '1.2' ? '1.2' : '2004 4th Edition';
        $adlcp = $version === '1.2' ? 'http://www.adlnet.org/xsd/adlcp_rootv1p2' : 'http://www.adlnet.org/xsd/adlcp_v1p3';
        $organization ??= '<organization identifier="ORG1"><title>Kursus</title><item identifier="I1" identifierref="R1"><title>Pelajaran</title></item></organization>';
        $resources ??= '<resource identifier="R1" type="webcontent" adlcp:scormtype="sco" href="' . htmlspecialchars($href) . '"><file href="' . htmlspecialchars(explode('?', $href)[0]) . '"/></resource>';
        $resources = str_replace('adlcp:scormtype', $version === '1.2' ? 'adlcp:scormtype' : 'adlcp:scormType', $resources);
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<manifest identifier="M1" version="1" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2" xmlns:adlcp="' . $adlcp . '">'
            . '<metadata><schema>ADL SCORM</schema><schemaversion>' . $schema . '</schemaversion></metadata>'
            . '<organizations default="ORG1">' . $organization . '</organizations>'
            . '<resources>' . $resources . '</resources></manifest>';
    }

    /** Paket SCORM kecil: manifest + berkas pembuka. $prefix = folder teratas (mis. "Paket/"). */
    public static function scorm(string $version = '1.2', string $launchHtml = '<html><head><title>SCO</title></head><body>SCO</body></html>', string $prefix = '', ?string $manifest = null): string
    {
        return self::zip([
            $prefix . 'imsmanifest.xml' => $manifest ?? self::scormManifest($version),
            $prefix . 'index_lms.html' => $launchHtml,
            $prefix . 'aset/gaya.css' => 'body{font-family:sans-serif}',
        ]);
    }
}
