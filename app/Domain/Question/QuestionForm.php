<?php
declare(strict_types=1);

namespace App\Domain\Question;

/**
 * Kebalikan QuestionType::fromForm: soal kanonik → nilai input form, plus baris kosong
 * secukupnya untuk jawaban baru. Template form selalu dirender dari bentuk input ini,
 * baik saat membuat, mengubah, maupun menampilkan ulang input yang tidak valid.
 */
final class QuestionForm
{
    /** Jumlah baris minimal per daftar baris, per tipe. */
    private const ROWS = [
        'multichoice' => ['answer' => 4],
        'shortanswer' => ['answer' => 3],
        'numerical' => ['answer' => 2, 'unit' => 1],
        'matching' => ['sub' => 4],
    ];
    private const MORE = 3;

    /** @return array<string,mixed> */
    public static function fromQuestion(array $q, int $categoryId): array
    {
        $d = $q['data'];
        $text = fn (?array $t) => (string) ($t['text'] ?? '');
        $f = [
            'category_id' => $categoryId,
            'name' => $q['name'],
            'questiontext' => $q['qtype'] === 'cloze' ? ClozeSyntax::build($q['questiontext'], $d['subquestions'] ?? []) : $q['questiontext'],
            'questiontextformat' => $q['questiontextformat'],
            'generalfeedback' => $q['generalfeedback'],
            'generalfeedbackformat' => $q['generalfeedbackformat'],
            'defaultgrade' => self::num((float) $q['defaultgrade']),
            'penalty' => self::num((float) $q['penalty']),
            'idnumber' => $q['idnumber'],
        ];
        $combined = fn () => [
            'correctfeedback' => $text($d['correctfeedback'] ?? null),
            'partiallycorrectfeedback' => $text($d['partiallycorrectfeedback'] ?? null),
            'incorrectfeedback' => $text($d['incorrectfeedback'] ?? null),
            'shownumcorrect' => !empty($d['shownumcorrect']),
        ];
        $answers = fn (bool $tolerance = false) => array_map(fn ($a) => [
            'text' => (string) $a['text'],
            'fraction' => Fraction::toPercent((float) $a['fraction']),
            'feedback' => $text($a['feedback'] ?? null),
        ] + ($tolerance ? ['tolerance' => self::num((float) ($a['tolerance'] ?? 0))] : []), $d['answers'] ?? []);

        $f += match ($q['qtype']) {
            'multichoice' => [
                'single' => !empty($d['single']), 'shuffleanswers' => !empty($d['shuffleanswers']),
                'answernumbering' => $d['answernumbering'] ?? 'abc', 'showstandardinstruction' => !empty($d['showstandardinstruction']),
                'answer' => $answers(),
            ] + $combined(),
            'truefalse' => [
                'correct' => ((float) ($d['answers'][1]['fraction'] ?? 0)) == 1.0 ? 'false' : 'true',
                'truefeedback' => $text($d['answers'][0]['feedback'] ?? null),
                'falsefeedback' => $text($d['answers'][1]['feedback'] ?? null),
            ],
            'shortanswer' => ['usecase' => !empty($d['usecase']), 'answer' => $answers()],
            'numerical' => [
                'answer' => $answers(true),
                'unit' => array_map(fn ($u) => ['unit' => $u['unit'], 'multiplier' => self::num((float) $u['multiplier'])], $d['units'] ?? []),
                'unitgradingtype' => (int) ($d['unitgradingtype'] ?? 0), 'unitpenalty' => self::num((float) ($d['unitpenalty'] ?? 0.1)),
                'showunits' => (int) ($d['showunits'] ?? 3), 'unitsleft' => !empty($d['unitsleft']),
            ],
            'matching' => [
                'shuffleanswers' => !empty($d['shuffleanswers']),
                'sub' => array_map(fn ($s) => ['text' => $text($s['text']), 'answer' => (string) $s['answer']], $d['subquestions'] ?? []),
            ] + $combined(),
            'essay' => [
                'responseformat' => $d['responseformat'] ?? 'editor', 'responserequired' => !empty($d['responserequired']),
                'responsefieldlines' => (int) ($d['responsefieldlines'] ?? 15),
                'minwordlimit' => $d['minwordlimit'] ?? '', 'maxwordlimit' => $d['maxwordlimit'] ?? '',
                'attachments' => (int) ($d['attachments'] ?? 0), 'attachmentsrequired' => (int) ($d['attachmentsrequired'] ?? 0),
                'filetypeslist' => (string) ($d['filetypeslist'] ?? ''),
                'graderinfo' => $text($d['graderinfo'] ?? null), 'responsetemplate' => $text($d['responsetemplate'] ?? null),
            ],
            default => [],
        };
        return $f;
    }

    /**
     * Pastikan setiap daftar baris punya baris kosong secukupnya.
     * @param bool $more tambah baris (tombol "Tambah baris")
     */
    public static function pad(string $qtype, array $form, bool $more = false): array
    {
        foreach (self::ROWS[$qtype] ?? [] as $key => $min) {
            $rows = is_array($form[$key] ?? null) ? array_values(array_filter($form[$key], 'is_array')) : [];
            $target = max(count($rows), $min) + ($more ? self::MORE : 0);
            while (count($rows) < $target) {
                $rows[] = [];
            }
            $form[$key] = $rows;
        }
        return $form;
    }

    /** @return bool tipe ini punya daftar baris yang bisa ditambah */
    public static function hasRows(string $qtype): bool
    {
        return isset(self::ROWS[$qtype]);
    }

    private static function num(float $v): string
    {
        $s = rtrim(rtrim(number_format($v, 7, '.', ''), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }
}
