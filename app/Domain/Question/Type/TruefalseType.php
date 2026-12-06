<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

final class TruefalseType extends AbstractType
{
    protected const DEFAULT_PENALTY = 1.0;

    public function qtype(): string
    {
        return 'truefalse';
    }

    public function label(): string
    {
        return 'Benar/Salah';
    }

    protected function defaultData(): array
    {
        return ['answers' => [
            ['text' => 'true', 'format' => 'moodle_auto_format', 'fraction' => 1.0, 'feedback' => self::emptyText()],
            ['text' => 'false', 'format' => 'moodle_auto_format', 'fraction' => 0.0, 'feedback' => self::emptyText()],
        ]];
    }

    protected function dataFromForm(array $in): array
    {
        $correct = self::str($in, 'correct');
        return ['answers' => [
            ['text' => 'true', 'format' => 'moodle_auto_format', 'fraction' => $correct === 'true' ? 1.0 : 0.0, 'feedback' => self::textField($in, 'truefeedback')],
            ['text' => 'false', 'format' => 'moodle_auto_format', 'fraction' => $correct === 'false' ? 1.0 : 0.0, 'feedback' => self::textField($in, 'falsefeedback')],
        ]];
    }

    protected function adjust(array $q): array
    {
        $q['penalty'] = 1.0;
        return $q;
    }

    protected function validateData(array $q): array
    {
        return self::maxFraction($q['data']['answers']) == 1.0 ? [] : ['correct' => 'Pilih jawaban yang benar.'];
    }
}
