<?php
declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;
use Throwable;

/**
 * Menampilkan halaman error berbahasa Indonesia. Detail exception hanya muncul jika APP_DEBUG.
 */
final class ErrorHandler
{
    private const MESSAGES = [
        400 => ['Permintaan tidak valid', 'Data yang dikirim tidak dapat diproses.'],
        403 => ['Akses ditolak', 'Anda tidak memiliki izin untuk membuka halaman ini.'],
        404 => ['Halaman tidak ditemukan', 'Alamat yang Anda buka tidak ada atau sudah dihapus.'],
        405 => ['Metode tidak diizinkan', 'Aksi ini tidak dapat dilakukan dengan cara tersebut.'],
        413 => ['File terlalu besar', 'Ukuran file melebihi batas yang diizinkan.'],
        419 => ['Sesi kedaluwarsa', 'Halaman sudah terlalu lama dibuka. Muat ulang halaman lalu coba lagi.'],
        429 => ['Terlalu banyak permintaan', 'Coba lagi beberapa saat lagi.'],
        500 => ['Terjadi kesalahan', 'Maaf, terjadi kesalahan di server. Silakan coba lagi.'],
    ];

    public function __construct(
        private ResponseFactoryInterface $responses,
        private View $view,
        private bool $debug,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, Throwable $e, bool $displayErrorDetails): ResponseInterface
    {
        $status = $e instanceof HttpException ? $e->getCode() : 500;
        if ($status < 400 || $status > 599) {
            $status = 500;
        }
        if ($status >= 500) {
            error_log(sprintf('[%s] %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
        }
        [$title, $text] = self::MESSAGES[$status] ?? self::MESSAGES[500];
        $response = $this->responses->createResponse($status);

        $wantsJson = str_contains($request->getHeaderLine('Accept'), 'application/json');
        if ($wantsJson) {
            $response->getBody()->write(json_encode(['error' => $title, 'message' => $text], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        }
        try {
            return $this->view->render($response, 'errors/error.twig', [
                'status' => $status,
                'title' => $title,
                'text' => $text,
                'detail' => $this->debug ? $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() : null,
            ], $status);
        } catch (Throwable) {
            $response->getBody()->write("<h1>$status $title</h1>");
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        }
    }
}
