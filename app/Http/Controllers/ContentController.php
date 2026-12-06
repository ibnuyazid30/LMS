<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Material\ContentToken;
use App\Infra\Storage\Storage;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * Menyajikan file paket HTML: /konten/{exp}/{sig}/{dir}/{path}. Tanpa session;
 * hak akses dibawa oleh token. Selalu dengan CSP sandbox agar skrip di dalamnya
 * berjalan dengan origin opaque (tidak bisa membaca cookie/DOM LMS).
 */
final class ContentController extends Controller
{
    public const SANDBOX = 'sandbox allow-scripts allow-forms allow-popups allow-modals';

    private const TYPES = [
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json', 'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml', 'csv' => 'text/csv; charset=utf-8',
        'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'ico' => 'image/x-icon', 'bmp' => 'image/bmp',
        'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'm4a' => 'audio/mp4',
        'mp4' => 'video/mp4', 'webm' => 'video/webm',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
        'pdf' => 'application/pdf', 'wasm' => 'application/wasm',
    ];

    public function __construct(private ContentToken $token, private Storage $storage)
    {
    }

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $dir = (string) $args['dir'];
        if (!$this->token->verify($dir, (int) $args['exp'], (string) $args['sig'])) {
            throw new HttpForbiddenException($request, 'Tautan konten kedaluwarsa. Muat ulang halaman materi.');
        }
        $path = (string) $args['path'];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, "\0") || str_contains($seg, '\\')) {
                throw new HttpNotFoundException($request);
            }
        }
        $key = "html/$dir/$path";
        if (!$this->storage->exists($key)) {
            throw new HttpNotFoundException($request);
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = self::TYPES[$ext] ?? 'application/octet-stream';
        $headers = [
            'Content-Security-Policy' => self::SANDBOX,
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'private, max-age=3600',
            'Referrer-Policy' => 'no-referrer',
        ];
        if ($this->storage->driver() === 's3') {
            // Redirect presigned akan memutus path relatif & header sandbox: proksikan lewat PHP.
            $response->getBody()->write($this->storage->read($key));
            $response = $response->withHeader('Content-Type', $mime)->withHeader('X-Content-Type-Options', 'nosniff');
            foreach ($headers as $k => $v) {
                $response = $response->withHeader($k, $v);
            }
            return $response;
        }
        return $this->storage->serve($response, $key, $mime, null, '/_konten/', $headers)->withoutHeader('Content-Disposition');
    }
}
