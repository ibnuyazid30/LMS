<?php
declare(strict_types=1);

namespace App\Domain\Material;

/**
 * Mengekstrak paket HTML (ZIP) dengan aman. SEMUA entri divalidasi lebih dulu
 * (path traversal, path absolut, symlink, skrip server, jumlah & ukuran, zip bomb)
 * sebelum satu file pun disimpan.
 */
final class ZipExtractor
{
    private const BLOCKED_EXT = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps', 'cgi', 'pl', 'py', 'sh',
        'asp', 'aspx', 'jsp', 'exe', 'bat', 'cmd', 'com', 'dll', 'htaccess', 'htpasswd',
    ];
    private const IGNORED = ['.ds_store', 'thumbs.db', 'desktop.ini'];

    public function __construct(
        private int $maxEntries = 2000,
        private int $maxTotalBytes = 200 * 1024 * 1024,
        private int $maxRatio = 100,
    ) {
    }

    /**
     * @param callable(string $relativePath, string $tmpFile):void $store
     * @param bool $requireIndex false untuk paket yang file pembukanya ditentukan lain (SCORM): entry = ''
     * @return array{entry:string,files:int,bytes:int}
     */
    public function extract(string $zipPath, callable $store, bool $requireIndex = true): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new \DomainException('File ZIP tidak valid atau rusak.');
        }
        try {
            $plan = $this->plan($zip, $requireIndex);
            foreach ($plan['files'] as $index => [$rel, $size]) {
                $tmp = $this->copyEntry($zip, $index, $size);
                try {
                    $store($rel, $tmp);
                } finally {
                    @unlink($tmp);
                }
            }
            return ['entry' => $plan['entry'], 'files' => count($plan['files']), 'bytes' => $plan['bytes']];
        } finally {
            $zip->close();
        }
    }

    /** @return array{entry:string,files:array<int,array{0:string,1:int}>,bytes:int} */
    private function plan(\ZipArchive $zip, bool $requireIndex): array
    {
        $files = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i, \ZipArchive::FL_UNCHANGED);
            if ($stat === false) {
                throw new \DomainException('File ZIP rusak.');
            }
            $raw = (string) $stat['name'];
            $name = str_replace('\\', '/', $raw);
            if (str_ends_with($name, '/')) {
                continue; // entri direktori
            }
            $lower = strtolower($name);
            if (str_starts_with($lower, '__macosx/') || in_array(strtolower(basename($name)), self::IGNORED, true)) {
                continue;
            }
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX
                && ((($attr >> 16) & 0170000) === 0120000)) {
                throw new \DomainException("Paket berisi symlink yang tidak diizinkan: $name");
            }
            $rel = $this->safePath($name);
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            $base = strtolower(basename($rel));
            if (in_array($ext, self::BLOCKED_EXT, true) || in_array(ltrim($base, '.'), self::BLOCKED_EXT, true)) {
                throw new \DomainException("File $rel tidak diizinkan di dalam paket.");
            }
            $size = (int) $stat['size'];
            $comp = (int) $stat['comp_size'];
            if ($size > 1048576 && $comp > 0 && $size / $comp > $this->maxRatio) {
                throw new \DomainException("File $rel mencurigakan (rasio kompresi terlalu tinggi).");
            }
            $total += $size;
            if ($total > $this->maxTotalBytes) {
                throw new \DomainException(sprintf('Isi paket terlalu besar setelah diekstrak (maksimal %d MB).', intdiv($this->maxTotalBytes, 1048576) ?: 1));
            }
            $files[$i] = [$rel, $size];
            if (count($files) > $this->maxEntries) {
                throw new \DomainException("Paket berisi terlalu banyak file (maksimal {$this->maxEntries}).");
            }
        }
        $names = array_column($files, 0);
        $set = array_flip($names);
        $entry = null;
        foreach (['index.html', 'index.htm'] as $candidate) {
            if (isset($set[$candidate])) {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null) {
            $tops = array_unique(array_map(static fn ($n) => explode('/', $n, 2)[0], $names));
            if (count($tops) === 1) {
                $top = reset($tops);
                foreach (["$top/index.html", "$top/index.htm"] as $candidate) {
                    if (isset($set[$candidate])) {
                        $entry = $candidate;
                        break;
                    }
                }
            }
        }
        if ($entry === null && $requireIndex) {
            throw new \DomainException('Paket harus berisi index.html (di folder utama atau di dalam satu folder).');
        }
        return ['entry' => $entry ?? '', 'files' => $files, 'bytes' => $total];
    }

    private function safePath(string $name): string
    {
        if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name) || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name)) {
            throw new \DomainException("Nama file di dalam paket tidak aman: $name");
        }
        $parts = [];
        foreach (explode('/', $name) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                throw new \DomainException("Nama file di dalam paket tidak aman: $name");
            }
            $parts[] = $seg;
        }
        if ($parts === []) {
            throw new \DomainException("Nama file di dalam paket tidak aman: $name");
        }
        return implode('/', $parts);
    }

    private function copyEntry(\ZipArchive $zip, int $index, int $declared): string
    {
        $in = $zip->getStreamIndex($index);
        if ($in === false) {
            throw new \DomainException('Gagal membaca isi paket.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'lmszip');
        $out = fopen($tmp, 'wb');
        $copied = stream_copy_to_stream($in, $out, $declared + 1);
        fclose($in);
        fclose($out);
        if ($copied === false || $copied > $declared) {
            @unlink($tmp);
            throw new \DomainException('Isi paket tidak konsisten dengan ukuran yang tercatat.');
        }
        return $tmp;
    }
}
