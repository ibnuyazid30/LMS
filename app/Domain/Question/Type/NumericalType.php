<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

final class NumericalType extends AbstractType
{
    public function qtype(): string
    {
        return 'numerical';
    }

    public function label(): string
    {
        return 'Numerik';
    }

    protected function defaultData(): array
    {
        return ['answers' => [], 'units' => [], 'unitgradingtype' => 0, 'unitpenalty' => 0.1, 'showunits' => 3, 'unitsleft' => false];
    }

    protected function dataFromForm(array $in): array
    {
        $answers = [];
        foreach (self::rows($in, 'answer') as $r) {
            $text = self::normalizeNumber(self::raw($r, 'text'));
            if ($text === '') {
                continue;
            }
            $answers[] = [
                'text' => $text, 'format' => 'moodle_auto_format', 'fraction' => self::fraction($r['fraction'] ?? '0'),
                'feedback' => self::textField($r, 'feedback'), 'tolerance' => self::number($r['tolerance'] ?? null, 0.0),
            ];
        }
        $units = [];
        foreach (self::rows($in, 'unit') as $r) {
            $unit = self::str($r, 'unit');
            if ($unit !== '') {
                $units[] = ['unit' => $unit, 'multiplier' => self::number($r['multiplier'] ?? null, 1.0)];
            }
        }
        return [
            'answers' => $answers, 'units' => $units,
            'unitgradingtype' => (int) ($in['unitgradingtype'] ?? 0), 'unitpenalty' => self::number($in['unitpenalty'] ?? null, 0.1),
            'showunits' => (int) ($in['showunits'] ?? 3), 'unitsleft' => self::bool($in, 'unitsleft'),
        ];
    }

    protected function validateData(array $q): array
    {
        $answers = $q['data']['answers'];
        if ($answers === []) {
            return ['answers' => 'Isi minimal satu jawaban.'];
        }
        foreach ($answers as $a) {
            if ($a['text'] !== '*' && !is_numeric($a['text'])) {
                return ['answers' => "Jawaban \"{$a['text']}\" bukan angka."];
            }
            if (!is_finite($a['tolerance']) || $a['tolerance'] < 0) {
                return ['answers' => 'Toleransi harus angka ≥ 0.'];
            }
        }
        if (self::badFraction($answers) || abs(self::maxFraction($answers) - 1) > 0.0000001) {
            return ['answers' => 'Salah satu jawaban harus bernilai 100%.'];
        }
        foreach ($q['data']['units'] as $u) {
            if (!is_finite($u['multiplier']) || $u['multiplier'] == 0) {
                return ['units' => "Pengali satuan \"{$u['unit']}\" tidak valid."];
            }
        }
        return [];
    }
}
