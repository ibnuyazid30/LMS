<?php
declare(strict_types=1);

namespace App\Http;

/**
 * Versi aset untuk query `?v=` (aset dikirim dengan cache immutable 1 tahun). Dihitung dari path,
 * ukuran, dan waktu ubah semua berkas di public/assets, sehingga setiap deploy yang mengubah
 * JS/CSS otomatis membuat URL baru. Bisa ditimpa dengan ASSET_VERSION di .env.
 */
final class AssetVersion
{
    public static function compute(string $dir): string
    {
        $parts = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile()) {
                $parts[] = substr($file->getPathname(), strlen($dir)) . ':' . $file->getSize() . ':' . $file->getMTime();
            }
        }
        sort($parts);
        return substr(md5(implode('|', $parts)), 0, 10);
    }
}
