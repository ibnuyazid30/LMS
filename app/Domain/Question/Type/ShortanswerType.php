<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

final class ShortanswerType extends AbstractType
{
    public function qtype(): string
    {
        return 'shortanswer';
    }

    public function label(): string
    {
        return 'Isian singkat';
    }

    protected function defaultData(): array
    {
        return ['usecase' => false, 'answers' => []];
    }

    protected function dataFromForm(array $in): array
    {
        $answers = [];
        foreach (self::rows($in, 'answer') as $r) {
            $text = self::str($r, 'text');
            if ($text === '') {
                continue;
            }
            $answers[] = ['text' => $text, 'format' => 'moodle_auto_format', 'fraction' => self::fraction($r['fraction'] ?? '0'), 'feedback' => self::textField($r, 'feedback')];
        }
        return ['usecase' => self::bool($in, 'usecase'), 'answers' => $answers];
    }

    protected function validateData(array $q): array
    {
        $answers = $q['data']['answers'];
        if ($answers === [] || self::badFraction($answers) || abs(self::maxFraction($answers) - 1) > 0.0000001) {
            return ['answers' => 'Isi minimal satu jawaban bernilai 100%.'];
        }
        return [];
    }
}
