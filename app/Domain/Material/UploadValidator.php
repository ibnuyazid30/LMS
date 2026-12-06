<?php
declare(strict_types=1);

namespace App\Domain\Material;

/**
 * Validasi file unggahan berdasarkan ISI file (magic bytes / struktur), bukan hanya ekstensi.
 * Semua kegagalan dilempar sebagai \DomainException berpesan bahasa Indonesia.
 */
final class UploadValidator
{
    public const DOCUMENT_MIMES = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'ppt' => 'application/vnd.ms-powerpoint',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
    ];
    private const OLE_MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** @return array{ext:string,mime:string} */
    public static function document(string $path, string $clientName, int $maxBytes): array
    {
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        if (!isset(self::DOCUMENT_MIMES[$ext])) {
            throw new \DomainException('Tipe file tidak didukung. Gunakan PDF, DOC/DOCX, PPT/PPTX, ODT, atau ODP.');
        }
        self::checkSize($path, $maxBytes);
        $head = (string) file_get_contents($path, false, null, 0, 8);
        $ok = match ($ext) {
            'pdf' => str_starts_with($head, '%PDF-'),
            'doc', 'ppt' => $head === self::OLE_MAGIC,
            'docx' => self::zipHas($path, ['[Content_Types].xml', 'word/document.xml']),
            'pptx' => self::zipHas($path, ['[Content_Types].xml', 'ppt/presentation.xml']),
            'odt', 'odp' => self::zipMimetype($path) === self::DOCUMENT_MIMES[$ext],
        };
        if (!$ok) {
            throw new \DomainException("Isi file tidak sesuai dengan ekstensi .$ext (file rusak atau bukan dokumen asli).");
        }
        return ['ext' => $ext, 'mime' => self::DOCUMENT_MIMES[$ext]];
    }

    /** @return 'html'|'zip' */
    public static function htmlPackage(string $path, string $clientName, int $maxBytes): string
    {
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        self::checkSize($path, $maxBytes);
        if ($ext === 'html' || $ext === 'htm') {
            $head = (string) file_get_contents($path, false, null, 0, 8192);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($head) ?: '';
            if (str_contains($head, "\0") || !(str_starts_with($mime, 'text/') || $mime === 'application/xhtml+xml')) {
                throw new \DomainException('File HTML tidak valid (bukan teks).');
            }
            return 'html';
        }
        if ($ext === 'zip') {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
                throw new \DomainException('File ZIP tidak valid atau rusak.');
            }
            $zip->close();
            return 'zip';
        }
        throw new \DomainException('Materi HTML harus berupa file .html atau paket .zip berisi index.html.');
    }

    public static function maxBytesLabel(int $maxBytes): string
    {
        return rtrim(rtrim(number_format($maxBytes / 1048576, 1, ',', ''), '0'), ',') . ' MB';
    }

    private static function checkSize(string $path, int $maxBytes): void
    {
        $size = (int) @filesize($path);
        if ($size <= 0) {
            throw new \DomainException('File kosong atau tidak terbaca.');
        }
        if ($size > $maxBytes) {
            throw new \DomainException(sprintf('File terlalu besar (maksimal %s).', self::maxBytesLabel($maxBytes)));
        }
    }

    /** @param list<string> $names */
    private static function zipHas(string $path, array $names): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        foreach ($names as $n) {
            if ($zip->locateName($n) === false) {
                $zip->close();
                return false;
            }
        }
        $zip->close();
        return true;
    }

    private static function zipMimetype(string $path): ?string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        $m = $zip->getFromName('mimetype');
        $zip->close();
        return $m === false ? null : trim($m);
    }
}
