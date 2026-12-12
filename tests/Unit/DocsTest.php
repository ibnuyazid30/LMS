<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Console;
use App\Infra\Config;
use PHPUnit\Framework\TestCase;

/** Menjaga dokumentasi tetap sesuai kode: tautan relatif hidup, perintah konsol yang disebut memang ada. */
final class DocsTest extends TestCase
{
    private const GUIDES = ['docs/instalasi-produksi.md', 'docs/keamanan.md', 'docs/panduan-admin.md',
        'docs/panduan-guru.md', 'docs/panduan-siswa.md', 'docs/tuning.md'];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return list<string> */
    private static function files(): array
    {
        return array_merge([self::root() . '/README.md', self::root() . '/loadtest/README.md'], glob(self::root() . '/docs/*.md') ?: []);
    }

    public function test_relative_links_resolve(): void
    {
        $broken = [];
        foreach (self::files() as $file) {
            preg_match_all('/\]\(([^)\s]+)\)/', (string) file_get_contents($file), $m);
            foreach ($m[1] as $link) {
                if (preg_match('#^(https?:|mailto:|\#)#', $link)) {
                    continue;
                }
                $path = dirname($file) . '/' . explode('#', $link)[0];
                if (!file_exists($path)) {
                    $broken[] = substr($file, strlen(self::root()) + 1) . " → $link";
                }
            }
        }
        self::assertSame([], $broken);
    }

    public function test_console_commands_mentioned_exist(): void
    {
        $names = (new Console(Config::fromArray([], self::root())))->names();
        $unknown = [];
        foreach (self::files() as $file) {
            preg_match_all('#bin/console ([a-z][a-z:-]*)#', (string) file_get_contents($file), $m);
            foreach (array_unique($m[1]) as $cmd) {
                if (!in_array($cmd, $names, true)) {
                    $unknown[] = substr($file, strlen(self::root()) + 1) . ": $cmd";
                }
            }
        }
        self::assertSame([], $unknown);
    }

    public function test_readme_links_every_guide(): void
    {
        $readme = (string) file_get_contents(self::root() . '/README.md');
        foreach (self::GUIDES as $guide) {
            self::assertStringContainsString("]($guide)", $readme, "README menautkan $guide");
        }
    }
}
