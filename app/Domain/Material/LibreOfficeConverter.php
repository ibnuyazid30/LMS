<?php
declare(strict_types=1);

namespace App\Domain\Material;

/**
 * soffice --headless --convert-to pdf. Setiap konversi memakai profil LibreOffice sendiri
 * (-env:UserInstallation) agar beberapa worker bisa berjalan bersamaan, dan dijalankan
 * dalam process group baru (setsid) sehingga saat timeout seluruh pohon proses
 * (soffice → oosplash → soffice.bin) bisa dibunuh sekaligus.
 */
final class LibreOfficeConverter implements DocumentConverter
{
    private ?bool $available = null;

    public function __construct(private string $binary = 'soffice', private int $timeoutSec = 180)
    {
    }

    public function available(): bool
    {
        return $this->available ??= $this->resolve() !== null;
    }

    public function convert(string $inputPath, string $outDir): string
    {
        $bin = $this->resolve() ?? throw new \RuntimeException('LibreOffice (soffice) tidak ditemukan.');
        $profile = sys_get_temp_dir() . '/lo-profile-' . bin2hex(random_bytes(6));
        mkdir($profile, 0700);
        $cmd = [$bin, '-env:UserInstallation=file://' . $profile, '--headless', '--norestore', '--nologo',
            '--nodefault', '--nolockcheck', '--convert-to', 'pdf', '--outdir', $outDir, $inputPath];
        $groupKill = function_exists('posix_kill') && is_executable('/usr/bin/setsid');
        if ($groupKill) {
            array_unshift($cmd, '/usr/bin/setsid');
        }
        try {
            $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
                ['HOME' => $profile, 'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8']);
            if (!is_resource($proc)) {
                throw new \RuntimeException('Gagal menjalankan LibreOffice.');
            }
            [$exit, $output] = $this->wait($proc, $pipes, $groupKill);
            $pdf = rtrim($outDir, '/') . '/' . pathinfo($inputPath, PATHINFO_FILENAME) . '.pdf';
            if ($exit !== 0 || !is_file($pdf) || filesize($pdf) === 0) {
                throw new \RuntimeException(sprintf('Konversi gagal (kode %d): %s', $exit, mb_substr(trim($output), -500)));
            }
            return $pdf;
        } finally {
            exec('rm -rf ' . escapeshellarg($profile));
        }
    }

    /**
     * @param resource $proc
     * @param array<int,resource> $pipes
     * @return array{0:int,1:string} [exit code, stdout+stderr]
     */
    private function wait($proc, array $pipes, bool $groupKill): array
    {
        $deadline = microtime(true) + $this->timeoutSec;
        $output = '';
        foreach ([1, 2] as $i) {
            stream_set_blocking($pipes[$i], false);
        }
        $pid = proc_get_status($proc)['pid'];
        while (true) {
            $status = proc_get_status($proc);
            $read = array_filter([$pipes[1], $pipes[2]], fn ($p) => !feof($p));
            if ($read) {
                $w = $e = null;
                @stream_select($read, $w, $e, 0, 200_000);
                foreach ($read as $p) {
                    $output .= (string) fread($p, 8192);
                }
            } else {
                usleep(100_000);
            }
            if (!$status['running']) {
                foreach ([1, 2] as $i) {
                    $output .= (string) stream_get_contents($pipes[$i]);
                    fclose($pipes[$i]);
                }
                proc_close($proc);
                return [(int) $status['exitcode'], $output];
            }
            if (microtime(true) > $deadline) {
                if ($groupKill) {
                    posix_kill(-$pid, SIGKILL);
                }
                proc_terminate($proc, SIGKILL);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                throw new ConversionTimeout("Konversi melebihi {$this->timeoutSec} detik.");
            }
        }
    }

    private function resolve(): ?string
    {
        if (str_contains($this->binary, '/')) {
            return is_file($this->binary) && is_executable($this->binary) ? $this->binary : null;
        }
        foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin') as $dir) {
            $p = rtrim($dir, '/') . '/' . $this->binary;
            if (is_file($p) && is_executable($p)) {
                return $p;
            }
        }
        return null;
    }
}
