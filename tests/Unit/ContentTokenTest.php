<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Material\ContentToken;
use App\Infra\Config;
use PHPUnit\Framework\TestCase;

final class ContentTokenTest extends TestCase
{
    private function token(string $key = 'kunci-rahasia-uji-yang-panjang-sekali'): ContentToken
    {
        return new ContentToken(Config::fromArray(['APP_KEY' => $key]));
    }

    public function test_url_round_trip(): void
    {
        $dir = str_repeat('a', 32);
        $url = $this->token()->url($dir, 'Paket Materi/index.html', 600);
        self::assertMatchesRegularExpression('#^/konten/(\d+)/([A-Za-z0-9_-]{32})/a{32}/Paket%20Materi/index\.html$#', $url);
        preg_match('#^/konten/(\d+)/([^/]+)/#', $url, $m);
        self::assertTrue($this->token()->verify($dir, (int) $m[1], $m[2]));
        self::assertGreaterThan(time() + 500, (int) $m[1]);
    }

    public function test_rejects_tampered_dir_expired_or_other_key(): void
    {
        $dir = str_repeat('b', 32);
        preg_match('#^/konten/(\d+)/([^/]+)/#', $this->token()->url($dir, 'index.html'), $m);
        self::assertFalse($this->token()->verify(str_repeat('c', 32), (int) $m[1], $m[2]), 'dir lain');
        self::assertFalse($this->token()->verify($dir, (int) $m[1] + 1, $m[2]), 'exp diubah');
        self::assertFalse($this->token('kunci-lain-yang-juga-panjang-sekali')->verify($dir, (int) $m[1], $m[2]));
        preg_match('#^/konten/(\d+)/([^/]+)/#', $this->token()->url($dir, 'index.html', -10), $old);
        self::assertFalse($this->token()->verify($dir, (int) $old[1], $old[2]), 'kedaluwarsa');
    }

    public function test_refuses_to_run_without_app_key(): void
    {
        $this->expectException(\RuntimeException::class);
        (new ContentToken(Config::fromArray([])))->url(str_repeat('a', 32), 'index.html');
    }
}
