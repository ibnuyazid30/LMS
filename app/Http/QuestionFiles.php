<?php
declare(strict_types=1);

namespace App\Http;

use App\Infra\Storage\Storage;
use Psr\Http\Message\ResponseInterface;

/** Mengirim file soal: gambar aman ditampilkan inline, selain itu diunduh; selalu ber-CSP sandbox. */
final class QuestionFiles
{
    public const INLINE = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'];
    public const CSP = "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox";

    /** @param array{storage_key:string,mime:string} $file */
    public static function serve(Storage $storage, ResponseInterface $response, array $file, string $name): ResponseInterface
    {
        $inline = in_array($file['mime'], self::INLINE, true);
        return $storage->serve($response, $file['storage_key'], $inline ? $file['mime'] : 'application/octet-stream',
            $inline ? null : basename($name), '/_files/', [
                'Content-Security-Policy' => self::CSP,
                // Isi sebuah versi tidak pernah berubah.
                'Cache-Control' => 'private, max-age=86400',
            ]);
    }
}
