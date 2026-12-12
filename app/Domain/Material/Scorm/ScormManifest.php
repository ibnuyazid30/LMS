<?php
declare(strict_types=1);

namespace App\Domain\Material\Scorm;

/**
 * Membaca imsmanifest.xml dari ZIP paket SCORM: versi (1.2/2004) dan berkas pembuka (SCO pertama
 * dari organization bawaan). Manifest boleh di akar ZIP atau di dalam satu folder teratas.
 * Aman: DOCTYPE ditolak sebelum parse, tanpa akses jaringan.
 */
final class ScormManifest
{
    private const MAX_BYTES = 1048576;

    /** @return array{version:'1.2'|'2004', base:string, launch:string, query:string} */
    public static function fromZip(string $zipPath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new \DomainException('File bukan ZIP yang valid.');
        }
        try {
            $base = self::locate($zip);
            $stat = $zip->statName($base . 'imsmanifest.xml');
            if ($stat === false || $stat['size'] > self::MAX_BYTES) {
                throw new \DomainException('File imsmanifest.xml tidak valid.');
            }
            $xml = (string) $zip->getFromName($base . 'imsmanifest.xml');
        } finally {
            $zip->close();
        }
        $m = self::parse($xml, $base);
        return ['version' => $m['version'], 'base' => $base, 'launch' => $m['launch'], 'query' => $m['query']];
    }

    /** Prefiks folder tempat manifest: '' (akar) atau "Folder/" (satu folder teratas). */
    private static function locate(\ZipArchive $zip): string
    {
        if ($zip->locateName('imsmanifest.xml') !== false) {
            return '';
        }
        $tops = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            $tops[explode('/', ltrim($name, '/'), 2)[0]] = true;
        }
        if (count($tops) === 1) {
            $prefix = array_key_first($tops) . '/';
            if ($zip->locateName($prefix . 'imsmanifest.xml') !== false) {
                return $prefix;
            }
        }
        throw new \DomainException('Paket SCORM harus berisi imsmanifest.xml.');
    }

    /** @return array{version:'1.2'|'2004', launch:string, query:string} */
    private static function parse(string $xml, string $base): array
    {
        $head = substr($xml, 0, 4096);
        if (stripos($head, '<!DOCTYPE') !== false || stripos($head, '<!ENTITY') !== false) {
            throw new \DomainException('File imsmanifest.xml tidak valid.');
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        if (!$ok || $doc->doctype !== null || $doc->documentElement?->localName !== 'manifest') {
            throw new \DomainException('File imsmanifest.xml tidak valid.');
        }
        $xp = new \DOMXPath($doc);
        $schema = trim((string) $xp->evaluate('string(//*[local-name()="metadata"]/*[local-name()="schemaversion"])'));
        $version = (str_contains($schema, '2004') || stripos($schema, 'CAM 1.3') !== false) ? '2004' : '1.2';

        $scos = [];
        foreach ($xp->query('//*[local-name()="resources"]/*[local-name()="resource"]') ?: [] as $r) {
            /** @var \DOMElement $r */
            $type = '';
            foreach ($r->attributes ?? [] as $attr) {
                if (strtolower($attr->localName) === 'scormtype') {
                    $type = strtolower(trim($attr->value));
                }
            }
            $href = trim($r->getAttribute('href'));
            if ($type === 'sco' && $href !== '') {
                $scos[$r->getAttribute('identifier')] = $href;
            }
        }
        if ($scos === []) {
            throw new \DomainException('Paket SCORM tidak berisi SCO yang bisa dimainkan.');
        }
        $href = self::firstInDefaultOrganization($xp, $scos) ?? reset($scos);
        [$path, $query] = array_pad(explode('?', $href, 2), 2, '');
        $path = ltrim(str_replace('\\', '/', rawurldecode($path)), '/');
        if ($path === '' || in_array('..', explode('/', $path), true)) {
            throw new \DomainException('File imsmanifest.xml tidak valid.');
        }
        return ['version' => $version, 'launch' => $base . $path, 'query' => $query];
    }

    /** @param array<string,string> $scos identifier → href */
    private static function firstInDefaultOrganization(\DOMXPath $xp, array $scos): ?string
    {
        $orgs = $xp->query('//*[local-name()="organizations"]');
        $default = $orgs && $orgs->length ? trim((string) $orgs->item(0)?->attributes?->getNamedItem('default')?->nodeValue) : '';
        $org = null;
        foreach ($xp->query('//*[local-name()="organizations"]/*[local-name()="organization"]') ?: [] as $o) {
            /** @var \DOMElement $o */
            if ($org === null || $o->getAttribute('identifier') === $default) {
                $org = $o;
                if ($o->getAttribute('identifier') === $default) {
                    break;
                }
            }
        }
        if ($org === null) {
            return null;
        }
        foreach ($xp->query('.//*[local-name()="item"]', $org) ?: [] as $item) {
            /** @var \DOMElement $item */
            $ref = $item->getAttribute('identifierref');
            if ($ref !== '' && isset($scos[$ref])) {
                return $scos[$ref];
            }
        }
        return null;
    }
}
