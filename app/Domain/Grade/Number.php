<?php
declare(strict_types=1);

namespace App\Domain\Grade;

/** Angka dari isian guru atau file: "85,5", "85.5", " 85 " → float; kosong → null. */
final class Number
{
    /** @throws \DomainException bila bukan angka */
    public static function parse(string $s): ?float
    {
        $s = trim(str_replace("\u{00A0}", '', $s));
        if ($s === '') {
            return null;
        }
        if (!preg_match('/^-?\d{1,9}(?:[.,]\d{1,6})?$/', $s)) {
            throw new \DomainException("\"$s\" bukan angka.");
        }
        return (float) str_replace(',', '.', $s);
    }

    /** Tampilan ringkas: 3 → "3", 2.5 → "2,5", 33.333 → "33,33". */
    public static function short(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }
}
