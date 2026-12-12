<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

/** Membaca angka yang diketik siswa: koma atau titik desimal, pemisah ribuan, notasi eksponen. */
final class NumberParser
{
    public static function parse(string $s): ?float
    {
        $s = str_replace([' ', "\u{00A0}"], '', trim($s));
        if ($s === '') {
            return null;
        }
        $comma = substr_count($s, ',');
        $dot = substr_count($s, '.');
        if ($comma > 0 && $dot > 0) {
            // Pemisah yang muncul terakhir adalah desimal: "1.234,5" atau "1,234.5".
            [$thousand, $decimal] = strrpos($s, ',') > strrpos($s, '.') ? ['.', ','] : [',', '.'];
            if (substr_count($s, $decimal) > 1) {
                return null;
            }
            $s = str_replace([$thousand, $decimal], ['', '.'], $s);
        } elseif ($comma === 1) {
            $s = str_replace(',', '.', $s);
        } elseif ($comma > 1) {
            $s = preg_match('/^[+-]?\d{1,3}(,\d{3})+$/', $s) ? str_replace(',', '', $s) : '';
        } elseif ($dot > 1) {
            $s = preg_match('/^[+-]?\d{1,3}(\.\d{3})+$/', $s) ? str_replace('.', '', $s) : '';
        }
        return preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $s) ? (float) $s : null;
    }
}
