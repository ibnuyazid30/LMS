<?php
declare(strict_types=1);

namespace App\Infra;

/** Sumber waktu. Bisa dibekukan di tes (set) agar batas waktu attempt dapat diuji. */
final class Clock
{
    private ?\DateTimeImmutable $fixed = null;

    public function now(): \DateTimeImmutable
    {
        return ($this->fixed ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function ts(): int
    {
        return $this->now()->getTimestamp();
    }

    public function set(?\DateTimeImmutable $at): void
    {
        $this->fixed = $at;
    }
}
