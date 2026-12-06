<?php
declare(strict_types=1);

namespace App\Infra\Storage;

use League\Flysystem\FilesystemOperator;
use Psr\Http\Message\ResponseInterface;

/**
 * Penyimpanan file (lokal atau S3-compatible) di luar web root.
 *
 * Penyajian file besar tidak dialirkan oleh PHP:
 *  - local + xaccel : PHP hanya mengirim header X-Accel-Redirect, Nginx yang mengalirkan file.
 *  - s3             : redirect 302 ke URL bertanda tangan yang berlaku singkat.
 *  - local + php    : fallback untuk server pengembangan (php -S) tanpa Nginx.
 */
final class Storage
{
    public function __construct(
        private FilesystemOperator $fs,
        private string $driver,
        private string $serveMode = 'xaccel',
    ) {
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function newKey(string $ext): string
    {
        $ext = strtolower($ext);
        if (!preg_match('/^[a-z0-9]{1,8}$/', $ext)) {
            $ext = 'bin';
        }
        return sprintf('files/%s/%s.%s', date('Y/m'), bin2hex(random_bytes(16)), $ext);
    }

    public function put(string $key, string $contents): void
    {
        $this->fs->write($key, $contents);
    }

    public function putFile(string $key, string $localPath): void
    {
        $h = fopen($localPath, 'rb');
        if ($h === false) {
            throw new \RuntimeException('File sumber tidak dapat dibaca.');
        }
        try {
            $this->fs->writeStream($key, $h);
        } finally {
            if (is_resource($h)) {
                fclose($h);
            }
        }
    }

    /** @param resource $stream */
    public function putStream(string $key, $stream): void
    {
        $this->fs->writeStream($key, $stream);
    }

    public function read(string $key): string
    {
        return $this->fs->read($key);
    }

    /** Salin ke file sementara lokal (mis. untuk LibreOffice). Pemanggil wajib menghapusnya. */
    public function toLocal(string $key): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lms');
        $out = fopen($tmp, 'wb');
        $in = $this->fs->readStream($key);
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        return $tmp;
    }

    public function delete(string $key): void
    {
        $this->fs->delete($key);
    }

    public function deleteDirectory(string $prefix): void
    {
        $this->fs->deleteDirectory($prefix);
    }

    public function exists(string $key): bool
    {
        return $this->fs->fileExists($key);
    }

    public function size(string $key): int
    {
        return $this->fs->fileSize($key);
    }

    /**
     * @param string|null $downloadName null = tampil inline
     * @param array<string,string> $headers header tambahan
     */
    public function serve(
        ResponseInterface $response,
        string $key,
        string $mime,
        ?string $downloadName,
        string $internalPrefix = '/_files/',
        array $headers = [],
    ): ResponseInterface {
        if ($this->driver === 's3') {
            $params = ['ResponseContentType' => $mime];
            if ($downloadName !== null) {
                $params['ResponseContentDisposition'] = self::disposition($downloadName);
            }
            $url = $this->fs->temporaryUrl($key, new \DateTimeImmutable('+10 minutes'), $params);
            return $response->withStatus(302)->withHeader('Location', $url)->withHeader('Cache-Control', 'private, no-store');
        }
        $response = $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', $downloadName === null ? 'inline' : self::disposition($downloadName))
            ->withHeader('X-Content-Type-Options', 'nosniff');
        foreach ($headers as $k => $v) {
            $response = $response->withHeader($k, $v);
        }
        if ($this->serveMode === 'xaccel') {
            // Nginx men-decode URI X-Accel-Redirect, jadi setiap segmen harus di-encode.
            $uri = implode('/', array_map('rawurlencode', explode('/', $key)));
            return $response->withHeader('X-Accel-Redirect', $internalPrefix . $uri);
        }
        return $this->stream($response, $key);
    }

    /** Alirkan isi file lewat PHP tanpa memuat seluruhnya ke memori. */
    public function stream(ResponseInterface $response, string $key): ResponseInterface
    {
        return $response
            ->withBody(new \Slim\Psr7\Stream($this->fs->readStream($key)))
            ->withHeader('Content-Length', (string) $this->fs->fileSize($key));
    }

    public static function disposition(string $name): string
    {
        $name = str_replace(["\r", "\n", '"', '\\', '/'], '', $name);
        $ascii = preg_replace('/[^\x20-\x7E]/', '', strtr($name, ['–' => '-', '—' => '-'])) ?: 'file';
        return sprintf('attachment; filename="%s"; filename*=UTF-8\'\'%s', $ascii, rawurlencode($name));
    }
}
