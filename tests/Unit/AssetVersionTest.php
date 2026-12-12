<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Http\AssetVersion;
use PHPUnit\Framework\TestCase;

final class AssetVersionTest extends TestCase
{
    public function test_changes_when_any_asset_changes_and_is_stable_otherwise(): void
    {
        $dir = sys_get_temp_dir() . '/aset-' . bin2hex(random_bytes(4));
        mkdir("$dir/vendor", 0777, true);
        file_put_contents("$dir/app.js", 'a');
        file_put_contents("$dir/vendor/lib.js", 'b');
        touch("$dir/app.js", 1_700_000_000);
        touch("$dir/vendor/lib.js", 1_700_000_000);
        $v1 = AssetVersion::compute($dir);
        self::assertMatchesRegularExpression('/^[0-9a-f]{10}$/', $v1);
        self::assertSame($v1, AssetVersion::compute($dir));
        touch("$dir/vendor/lib.js", 1_700_000_100);
        $v2 = AssetVersion::compute($dir);
        self::assertNotSame($v1, $v2, 'berkas di subfolder ikut dihitung');
        file_put_contents("$dir/app.js", 'ab');
        touch("$dir/app.js", 1_700_000_000);
        self::assertNotSame($v2, AssetVersion::compute($dir), 'ukuran berubah walau waktu sama');
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function test_pages_use_computed_version_when_not_configured(): void
    {
        $root = dirname(__DIR__, 2);
        $view = new \App\Http\View(\App\Infra\Config::fromArray(['APP_ENV' => 'testing'], $root));
        self::assertSame(AssetVersion::compute("$root/public/assets"), $view->twig()->getGlobals()['asset_version']);
        $fixed = new \App\Http\View(\App\Infra\Config::fromArray(['APP_ENV' => 'testing', 'ASSET_VERSION' => 'rilis-7'], $root));
        self::assertSame('rilis-7', $fixed->twig()->getGlobals()['asset_version']);
    }
}
