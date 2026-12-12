<?php
declare(strict_types=1);

namespace App\Domain\Grade;

/** Perhitungan nilai akhir berbobot (murni, tanpa database). */
final class FinalGrade
{
    /**
     * Σ(nilai 0–100 × bobot) ÷ Σ(bobot kolom yang dihitung), 2 desimal. Kolom berbobot 0 tidak dihitung;
     * kolom kosong dilewati, atau dihitung 0 bila $emptyAsZero. Tidak ada kolom yang dihitung → null.
     * @param list<array{pct:?float,weight:float}> $cols
     */
    public static function compute(array $cols, bool $emptyAsZero): ?float
    {
        $sum = 0.0;
        $weights = 0.0;
        foreach ($cols as $c) {
            $w = (float) $c['weight'];
            if ($w <= 0) {
                continue;
            }
            if ($c['pct'] === null && !$emptyAsZero) {
                continue;
            }
            $sum += ($c['pct'] ?? 0.0) * $w;
            $weights += $w;
        }
        return $weights > 0 ? round($sum / $weights, 2) : null;
    }

    public static function remark(?float $final, float $kkm): string
    {
        if ($final === null) {
            return '';
        }
        return $final >= $kkm ? 'Tuntas' : 'Belum tuntas';
    }
}
