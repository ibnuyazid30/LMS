<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

final class MultichoiceType extends AbstractType
{
    public const NUMBERING = ['abc', 'ABCD', '123', 'iii', 'IIII', 'none'];

    public function qtype(): string
    {
        return 'multichoice';
    }

    public function label(): string
    {
        return 'Pilihan ganda';
    }

    protected function defaultData(): array
    {
        return [
            'single' => true, 'shuffleanswers' => true, 'answernumbering' => 'abc', 'showstandardinstruction' => false,
            'correctfeedback' => ['text' => 'Jawaban Anda benar.', 'format' => 'html'],
            'partiallycorrectfeedback' => ['text' => 'Jawaban Anda sebagian benar.', 'format' => 'html'],
            'incorrectfeedback' => ['text' => 'Jawaban Anda salah.', 'format' => 'html'],
            'shownumcorrect' => true, 'answers' => [],
        ];
    }

    protected function dataFromForm(array $in): array
    {
        $answers = [];
        foreach (self::rows($in, 'answer') as $r) {
            $text = self::formText(self::raw($r, 'text'));
            if ($text === '') {
                continue;
            }
            $answers[] = ['text' => $text, 'format' => 'html', 'fraction' => self::fraction($r['fraction'] ?? '0'), 'feedback' => self::textField($r, 'feedback')];
        }
        $numbering = self::str($in, 'answernumbering');
        return [
            'single' => self::bool($in, 'single'),
            'shuffleanswers' => self::bool($in, 'shuffleanswers'),
            'answernumbering' => in_array($numbering, self::NUMBERING, true) ? $numbering : 'abc',
            'showstandardinstruction' => self::bool($in, 'showstandardinstruction'),
            'correctfeedback' => self::textField($in, 'correctfeedback'),
            'partiallycorrectfeedback' => self::textField($in, 'partiallycorrectfeedback'),
            'incorrectfeedback' => self::textField($in, 'incorrectfeedback'),
            'shownumcorrect' => self::bool($in, 'shownumcorrect'),
            'answers' => $answers,
        ];
    }

    protected function validateData(array $q): array
    {
        $answers = $q['data']['answers'];
        if (count($answers) < 2) {
            return ['answers' => 'Isi minimal dua pilihan jawaban.'];
        }
        if (self::badFraction($answers)) {
            return ['answers' => 'Nilai jawaban tidak valid.'];
        }
        if ($q['data']['single']) {
            return abs(self::maxFraction($answers) - 1) < 0.0000001 ? [] : ['answers' => 'Salah satu pilihan harus bernilai 100%.'];
        }
        $positive = array_sum(array_filter(array_column($answers, 'fraction'), fn ($f) => $f > 0));
        return abs($positive - 1) < 0.0001 ? [] : ['answers' => 'Jumlah nilai pilihan yang positif harus 100%.'];
    }
}
