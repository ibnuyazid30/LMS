<?php
declare(strict_types=1);

namespace App\Worker;

use App\Infra\Queue;
use Psr\Container\ContainerInterface;

/**
 * Worker background: mengambil job dari Queue lalu menjalankan handler yang sesuai.
 * Gagal → dicoba ulang dengan jeda (retryDelays), setelah maxAttempts → dead letter.
 */
final class Worker
{
    /** @var list<int> jeda (detik) sebelum percobaan ke-2, ke-3, ... */
    public array $retryDelays = [10, 60];
    public int $maxAttempts = 3;
    private bool $stopping = false;
    /** @var list<array{every:int,next:int,fn:callable}> */
    private array $ticks = [];

    /** @param array<string,class-string<JobHandler>> $handlers */
    public function __construct(
        private Queue $queue,
        private ContainerInterface $container,
        private array $handlers,
    ) {
    }

    /** Tugas periodik (mis. memindai attempt yang lewat batas waktu). */
    public function every(int $seconds, callable $fn): void
    {
        $this->ticks[] = ['every' => $seconds, 'next' => 0, 'fn' => $fn];
    }

    public function run(int $maxJobs = 1000, int $memoryLimitMb = 192): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stopping = true);
            pcntl_signal(SIGINT, fn () => $this->stopping = true);
        }
        $this->every(60, fn () => $this->queue->recoverStale(600));
        $this->log('Worker berjalan.');
        $done = 0;
        while (!$this->stopping) {
            $this->runTicks();
            if ($this->runOnce(2)) {
                $done++;
            }
            // Restart berkala agar kebocoran memori tidak menumpuk (dijalankan ulang oleh supervisor).
            if ($done >= $maxJobs || memory_get_usage(true) > $memoryLimitMb * 1048576) {
                $this->log('Batas job/memori tercapai, worker berhenti untuk di-restart.');
                break;
            }
        }
        $this->log('Worker berhenti.');
    }

    /** Proses satu job jika ada. True jika ada job yang diproses. */
    public function runOnce(int $timeoutSec): bool
    {
        $job = $this->queue->reserve($timeoutSec);
        if ($job === null) {
            return false;
        }
        $class = $this->handlers[$job['type']] ?? null;
        if ($class === null) {
            $this->queue->bury($job, 'Tipe job tidak dikenal: ' . $job['type']);
            $this->log("Job {$job['id']} dibuang: tipe {$job['type']} tidak dikenal.");
            return true;
        }
        /** @var JobHandler $handler */
        $handler = $this->container->get($class);
        $start = microtime(true);
        try {
            $handler->handle($job['payload']);
            $this->queue->ack($job);
            $this->log(sprintf('Job %s (%s) selesai dalam %.2f s.', $job['id'], $job['type'], microtime(true) - $start));
        } catch (\Throwable $e) {
            if ($job['attempts'] >= $this->maxAttempts) {
                $this->queue->bury($job, $e->getMessage());
                try {
                    $handler->failed($job['payload'], $e);
                } catch (\Throwable $inner) {
                    $this->log('Handler failed() error: ' . $inner->getMessage());
                }
                $this->log("Job {$job['id']} ({$job['type']}) gagal permanen: {$e->getMessage()}");
            } else {
                $delays = $this->retryDelays ?: [60];
                $delay = $delays[min($job['attempts'] - 1, count($delays) - 1)];
                $this->queue->release($job, $delay);
                $this->log("Job {$job['id']} ({$job['type']}) gagal (percobaan {$job['attempts']}), diulang {$delay}s: {$e->getMessage()}");
            }
        }
        return true;
    }

    private function runTicks(): void
    {
        $now = time();
        foreach ($this->ticks as &$t) {
            if ($now >= $t['next']) {
                $t['next'] = $now + $t['every'];
                try {
                    ($t['fn'])();
                } catch (\Throwable $e) {
                    $this->log('Tugas periodik gagal: ' . $e->getMessage());
                }
            }
        }
    }

    private function log(string $msg): void
    {
        if (PHP_SAPI === 'cli' && !defined('PHPUNIT_COMPOSER_INSTALL')) {
            fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL);
        }
    }
}
