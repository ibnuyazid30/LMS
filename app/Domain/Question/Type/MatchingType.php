<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

final class MatchingType extends AbstractType
{
    public function qtype(): string
    {
        return 'matching';
    }

    public function label(): string
    {
        return 'Menjodohkan';
    }

    protected function defaultData(): array
    {
        return [
            'shuffleanswers' => true,
            'correctfeedback' => ['text' => 'Jawaban Anda benar.', 'format' => 'html'],
            'partiallycorrectfeedback' => ['text' => 'Jawaban Anda sebagian benar.', 'format' => 'html'],
            'incorrectfeedback' => ['text' => 'Jawaban Anda salah.', 'format' => 'html'],
            'shownumcorrect' => true, 'subquestions' => [],
        ];
    }

    protected function dataFromForm(array $in): array
    {
        $subs = [];
        foreach (self::rows($in, 'sub') as $r) {
            $text = self::formText(self::raw($r, 'text'));
            $answer = self::str($r, 'answer');
            if ($text === '' && $answer === '') {
                continue;
            }
            $subs[] = ['text' => ['text' => $text, 'format' => 'html'], 'answer' => $answer];
        }
        return [
            'shuffleanswers' => self::bool($in, 'shuffleanswers'),
            'correctfeedback' => self::textField($in, 'correctfeedback'),
            'partiallycorrectfeedback' => self::textField($in, 'partiallycorrectfeedback'),
            'incorrectfeedback' => self::textField($in, 'incorrectfeedback'),
            'shownumcorrect' => self::bool($in, 'shownumcorrect'),
            'subquestions' => $subs,
        ];
    }

    protected function validateData(array $q): array
    {
        $pairs = 0;
        foreach ($q['data']['subquestions'] as $s) {
            if ($s['text']['text'] !== '' && $s['answer'] === '') {
                return ['subquestions' => 'Setiap soal harus punya jawaban.'];
            }
            if ($s['text']['text'] !== '') {
                $pairs++;
            }
        }
        if ($pairs < 2) {
            return ['subquestions' => 'Isi minimal 2 pasangan soal–jawaban.'];
        }
        if (count($q['data']['subquestions']) < 3) {
            return ['subquestions' => 'Isi minimal 3 jawaban (boleh berupa pengecoh tanpa soal).'];
        }
        return [];
    }
}
