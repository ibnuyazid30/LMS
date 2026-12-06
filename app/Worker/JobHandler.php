<?php
declare(strict_types=1);

namespace App\Worker;

interface JobHandler
{
    /** @param array<string,mixed> $payload */
    public function handle(array $payload): void;

    /** Dipanggil sekali saat job gagal permanen (setelah semua percobaan). */
    public function failed(array $payload, \Throwable $error): void;
}
