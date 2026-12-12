<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\Question\Fraction;
use App\Domain\Question\TextFormatter;

/**
 * Menyiapkan soal kanonik untuk ditampilkan: semua teks dirender ke HTML (sudah disanitasi
 * saat disimpan; teks polos di-escape) dengan @@PLUGINFILE@@ diganti URL file soal.
 */
final class QuestionPreview
{
    /** @param callable(string $area, string $name):string $fileUrl */
    public static function build(array $q, callable $fileUrl): array
    {
        $html = fn (string $text, string $format, string $area) => TextFormatter::toHtml($text, $format, fn (string $n) => $fileUrl($area, $n));
        $t = fn (?array $x, string $area) => $x === null ? '' : $html((string) $x['text'], (string) $x['format'], $area);
        $esc = fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $d = $q['data'];
        $answers = [];
        foreach ($d['answers'] ?? [] as $i => $a) {
            $answers[] = [
                'html' => $html((string) $a['text'], (string) $a['format'], "answer:$i"),
                'percent' => Fraction::toPercent((float) $a['fraction']),
                'correct' => (float) $a['fraction'] > 0,
                'feedback' => $t($a['feedback'] ?? null, "answerfeedback:$i"),
                'tolerance' => isset($a['tolerance']) ? (float) $a['tolerance'] : null,
            ];
        }
        $view = [
            'questiontext' => $html($q['questiontext'], $q['questiontextformat'], 'questiontext'),
            'generalfeedback' => $html($q['generalfeedback'], $q['generalfeedbackformat'], 'generalfeedback'),
            'answers' => $answers,
            'hints' => array_map(fn ($h, $i) => $t($h, "hint:$i"), $d['hints'] ?? [], array_keys($d['hints'] ?? [])),
            'feedback' => [
                'correct' => $t($d['correctfeedback'] ?? null, 'correctfeedback'),
                'partial' => $t($d['partiallycorrectfeedback'] ?? null, 'partiallycorrectfeedback'),
                'incorrect' => $t($d['incorrectfeedback'] ?? null, 'incorrectfeedback'),
            ],
        ];
        if ($q['qtype'] === 'matching') {
            $view['pairs'] = [];
            $view['distractors'] = [];
            foreach ($d['subquestions'] as $i => $s) {
                if (trim(strip_tags((string) $s['text']['text'], '<img>')) === '') {
                    $view['distractors'][] = $esc((string) $s['answer']);
                } else {
                    $view['pairs'][] = ['html' => $t($s['text'], "subquestion:$i"), 'answer' => $esc((string) $s['answer'])];
                }
            }
        }
        if ($q['qtype'] === 'essay') {
            $view['graderinfo'] = $t($d['graderinfo'] ?? null, 'graderinfo');
            $view['responsetemplate'] = $t($d['responsetemplate'] ?? null, 'responsetemplate');
        }
        if ($q['qtype'] === 'cloze') {
            // Penanda {#n} diganti kotak bernomor; rincian tiap isian ditampilkan di bawah.
            $view['questiontext'] = (string) preg_replace('/\{#(\d+)\}/', '<span class="cloze-gap">[$1]</span>', $view['questiontext']);
            $view['subquestions'] = array_map(fn ($s) => [
                'type' => $s['type'], 'weight' => $s['weight'],
                'answers' => array_map(fn ($a) => [
                    'text' => $esc((string) $a['text']), 'percent' => Fraction::toPercent((float) $a['fraction']),
                    'correct' => (float) $a['fraction'] > 0, 'feedback' => $esc((string) $a['feedback']),
                    'tolerance' => isset($a['tolerance']) && (float) $a['tolerance'] != 0.0 ? (float) $a['tolerance'] : null,
                ], $s['answers']),
            ], $d['subquestions']);
        }
        return $view;
    }
}
