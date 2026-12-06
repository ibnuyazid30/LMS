<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

use App\Domain\Question\ClozeSyntax;

/** Cloze (multianswer): teks soal berisi isian {1:SHORTANSWER:=...} yang disimpan sebagai {#n}. */
final class ClozeType extends AbstractType
{
    public function qtype(): string
    {
        return 'cloze';
    }

    public function label(): string
    {
        return 'Cloze (isian rumpang)';
    }

    protected function defaultData(): array
    {
        return ['subquestions' => []];
    }

    public function fromForm(array $in): array
    {
        $q = parent::fromForm($in);
        $parsed = ClozeSyntax::parse($q['questiontext']);
        $q['questiontext'] = $parsed['text'];
        $q['data']['subquestions'] = $parsed['subquestions'];
        // Seperti Moodle: nilai soal cloze = jumlah bobot isian.
        $q['defaultgrade'] = (float) array_sum(array_column($parsed['subquestions'], 'weight'));
        return $q;
    }

    protected function dataFromForm(array $in): array
    {
        return ['subquestions' => []];
    }

    protected function validateData(array $q): array
    {
        $subs = $q['data']['subquestions'];
        if ($subs === []) {
            return ['questiontext' => 'Teks soal harus berisi minimal satu isian, mis. {1:SHORTANSWER:=jawaban}.'];
        }
        foreach ($subs as $i => $sq) {
            $n = $i + 1;
            if ($sq['answers'] === [] || self::badFraction($sq['answers']) || self::maxFraction($sq['answers']) <= 0) {
                return ['questiontext' => "Isian ke-$n tidak punya jawaban benar (gunakan = atau %nilai%)."];
            }
            if ($sq['type'] === 'numerical') {
                foreach ($sq['answers'] as $a) {
                    if ($a['text'] !== '*' && !is_numeric($a['text'])) {
                        return ['questiontext' => "Isian ke-$n: jawaban \"{$a['text']}\" bukan angka."];
                    }
                }
            }
        }
        return [];
    }
}
