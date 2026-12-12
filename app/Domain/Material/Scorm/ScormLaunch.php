<?php
declare(strict_types=1);

namespace App\Domain\Material\Scorm;

use App\Domain\Material\ContentToken;
use App\Http\AssetVersion;
use App\Infra\Config;

/**
 * Peluncuran paket SCORM di iframe ber-sandbox. Token `scorm` (per siswa, per materi, bertanda
 * tangan HMAC dan terikat ke folder paket) membuat ContentController menyisipkan API SCORM ke file
 * pembuka. Konten tetap ber-origin opaque: data hanya keluar lewat postMessage ke halaman materi.
 */
final class ScormLaunch
{
    private const MODES = ['normal' => 'n', 'preview' => 'p'];

    private ?string $assetVersion = null;

    public function __construct(private ContentToken $token, private Config $config)
    {
    }

    /** @param array<string,mixed> $material baris materi berjenis scorm */
    public function url(array $material, int $userId, string $mode): string
    {
        $dir = basename((string) $material['html_dir']);
        $exp = time() + ContentToken::TTL;
        $m = self::MODES[$mode] ?? throw new \InvalidArgumentException("Mode tidak dikenal: $mode");
        $payload = sprintf('%d.%d.%s.%d', (int) $material['id'], $userId, $m, $exp);
        $token = $payload . '.' . $this->sign($dir, $payload);
        $query = (string) ($material['scorm_query'] ?? '');
        return $this->token->url($dir, (string) $material['html_entry']) . '?' . ($query !== '' ? $query . '&' : '') . 'scorm=' . $token;
    }

    /** @return array{material_id:int,user_id:int,mode:string}|null */
    public function verify(string $dir, string $token): ?array
    {
        if (!preg_match('/^(\d{1,18})\.(\d{1,18})\.([np])\.(\d{1,12})\.([A-Za-z0-9_-]{32})$/', $token, $t)) {
            return null;
        }
        $payload = "$t[1].$t[2].$t[3].$t[4]";
        if ((int) $t[4] < time() || !hash_equals($this->sign($dir, $payload), $t[5])) {
            return null;
        }
        return ['material_id' => (int) $t[1], 'user_id' => (int) $t[2], 'mode' => $t[3] === 'n' ? 'normal' : 'preview'];
    }

    /**
     * Sisipkan data awal + API tepat setelah <head>, atau setelah <html>, atau setelah <!DOCTYPE>,
     * atau di awal dokumen, sehingga API sudah ada sebelum skrip paket mana pun berjalan.
     * @param array{version:string,mode:string,cmi:array<string,string>} $boot
     */
    public function inject(string $html, array $boot): string
    {
        $json = json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        // U+2028/2029 aman di JSON tetapi tidak di semua parser JS lama.
        $json = str_replace(["\u{2028}", "\u{2029}"], [' ', ' '], $json);
        $snippet = '<script>window.LMS_SCORM=' . $json . ';</script>'
            . '<script src="/assets/scorm-api.js?v=' . rawurlencode($this->assetVersion()) . '"></script>';
        foreach (['/<head\b[^>]*>/i', '/<html\b[^>]*>/i', '/<!doctype\b[^>]*>/i'] as $re) {
            if (preg_match($re, $html, $m, PREG_OFFSET_CAPTURE)) {
                $at = $m[0][1] + strlen($m[0][0]);
                return substr($html, 0, $at) . $snippet . substr($html, $at);
            }
        }
        return $snippet . $html;
    }

    private function sign(string $dir, string $payload): string
    {
        $key = (string) $this->config->get('APP_KEY', '');
        if (strlen($key) < 16) {
            throw new \RuntimeException('APP_KEY belum diisi (minimal 16 karakter).');
        }
        $mac = hash_hmac('sha256', "scorm|$dir|$payload", $key, true);
        return substr(rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), 0, 32);
    }

    private function assetVersion(): string
    {
        if ($this->assetVersion === null) {
            $v = (string) $this->config->get('ASSET_VERSION', '');
            $this->assetVersion = $v !== '' ? $v : AssetVersion::compute($this->config->path('public/assets'));
        }
        return $this->assetVersion;
    }
}
