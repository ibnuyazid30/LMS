<?php
declare(strict_types=1);

namespace App\Domain\Question;

/** Nilai jawaban Moodle: disimpan sebagai pecahan −1..1, ditulis sebagai persen. */
final class Fraction
{
    public const CHOICES = ['100', '90', '83.33333', '80', '75', '70', '66.66667', '60', '50', '40', '33.33333', '30',
        '25', '20', '16.66667', '14.28571', '12.5', '11.11111', '10', '5', '0', '-5', '-10', '-11.11111', '-12.5',
        '-14.28571', '-16.66667', '-20', '-25', '-30', '-33.33333', '-40', '-50', '-60', '-66.66667', '-70', '-75',
        '-80', '-83.33333', '-90', '-100'];

    public static function fromPercent(string $percent): float
    {
        $p = trim($percent);
        if (!is_numeric($p) || (float) $p < -100 || (float) $p > 100) {
            throw new \DomainException("Nilai jawaban \"$percent\" tidak valid (harus −100 sampai 100).");
        }
        return round((float) $p / 100, 7) + 0.0;
    }

    public static function toPercent(float $fraction): string
    {
        $p = round($fraction * 100, 5);
        if ($p == 0) {
            return '0';
        }
        return rtrim(rtrim(number_format($p, 5, '.', ''), '0'), '.');
    }
}
