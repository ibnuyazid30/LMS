<?php
declare(strict_types=1);

namespace App\Console;

use App\Infra\Config;
use App\Infra\Db;
use App\Infra\Migrator;
use App\Kernel;
use Psr\Container\ContainerInterface;

/**
 * Perintah CLI sederhana: bin/console <perintah> [--opsi=nilai]
 */
final class Console
{
    private ?ContainerInterface $container = null;

    public function __construct(private Config $config)
    {
        date_default_timezone_set((string) $config->get('APP_TIMEZONE', 'Asia/Jakarta'));
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? 'help';
        $opts = [];
        foreach (array_slice($argv, 2) as $arg) {
            if (preg_match('/^--([a-z0-9-]+)(?:=(.*))?$/', $arg, $m)) {
                $opts[$m[1]] = $m[2] ?? true;
            }
        }
        $commands = $this->commands();
        if (!isset($commands[$command])) {
            $this->line('Perintah tersedia:');
            foreach ($commands as $name => [$desc]) {
                $this->line(sprintf('  %-16s %s', $name, $desc));
            }
            return $command === 'help' ? 0 : 1;
        }
        try {
            return (int) ($commands[$command][1])($opts);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'Gagal: ' . $e->getMessage() . PHP_EOL);
            return 1;
        }
    }

    /** @return array<string,array{0:string,1:callable}> */
    private function commands(): array
    {
        return [
            'migrate' => ['Terapkan migrasi database', function (): int {
                $applied = (new Migrator($this->get(Db::class), $this->config->path('migrations')))->run();
                $this->line($applied ? 'Diterapkan: ' . implode(', ', $applied) : 'Database sudah terbaru.');
                return 0;
            }],
            'seed' => ['Isi data contoh (--siswa=1700)', function (array $o): int {
                $seeder = $this->get(\App\Seed\DemoSeeder::class);
                $summary = $seeder->run((int) ($o['siswa'] ?? 1700), 5, fn (string $m) => $this->line($m));
                $this->line(json_encode($summary));
                $this->line('Akun: admin/admin12345 (wajib ganti), guru1..guru5/guru12345, siswa0001../siswa123');
                return 0;
            }],
            'worker' => ['Jalankan worker background (--max-jobs=1000)', function (array $o): int {
                $worker = $this->get(\App\Worker\Worker::class);
                $attempts = $this->get(\App\Domain\Quiz\AttemptService::class);
                // Kirim otomatis attempt yang waktunya habis: cek ZSET Redis tiap 5 detik, sapu DB tiap menit.
                $worker->every(5, fn () => $attempts->finalizeDue(time(), false));
                $worker->every(60, fn () => $attempts->finalizeDue(time(), true));
                $worker->run((int) ($o['max-jobs'] ?? 1000));
                return 0;
            }],
            'loadtest:prepare' => ['Siapkan kuis load test di UJIAN-BERSAMA (menghapus attempt lamanya)', function (): int {
                $this->line(json_encode($this->get(\App\LoadTest\ExamFixture::class)->prepare()));
                return 0;
            }],
            'loadtest:verify' => ['Periksa hasil load test: semua jawaban final tersimpan (--kuis=ID)', function (array $o): int {
                $r = $this->get(\App\LoadTest\Verifier::class)->verify((int) ($o['kuis'] ?? 0));
                $this->line(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                $ok = \App\LoadTest\Verifier::passed($r);
                $this->line($ok ? 'LULUS: tidak ada jawaban yang hilang.' : 'GAGAL: ada jawaban hilang/salah atau attempt belum selesai dinilai.');
                return $ok ? 0 : 1;
            }],
            'queue:stats' => ['Tampilkan isi antrean', function (): int {
                foreach ($this->get(\App\Infra\Queue::class)->stats() as $k => $v) {
                    $this->line(sprintf('%-10s %d', $k, $v));
                }
                return 0;
            }],
        ];
    }

    /** @template T @param class-string<T> $id @return T */
    public function get(string $id): mixed
    {
        $this->container ??= Kernel::container($this->config);
        return $this->container->get($id);
    }

    public function line(string $text): void
    {
        fwrite(STDOUT, $text . PHP_EOL);
    }
}
