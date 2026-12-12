<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\Quiz\Grader;

/**
 * Menyusun data tampilan satu slot attempt (pengerjaan atau tinjauan) dari layout, bagian soal
 * (QuestionRenderer::parts), baris jawaban, dan — untuk tinjauan — kebijakan & umpan balik.
 * Pilihan disusun menurut urutan tampilan, tetapi nilai input selalu indeks asli.
 */
final class AttemptView
{
    /**
     * @param array<string,mixed>|null $answer baris attempt_answers (response ter-decode)
     * @param array{responses:bool,marks:bool,correct:bool,feedback:bool}|null $policy null = mode pengerjaan
     * @param array<string,mixed>|null $feedback QuestionRenderer::feedback (hanya bila policy.feedback/correct)
     * @param array<string,mixed>|null $question soal kanonik (hanya untuk tinjauan dengan umpan balik)
     */
    public static function slot(array $layout, array $parts, ?array $answer, ?array $policy = null, ?array $feedback = null, ?array $question = null): array
    {
        $review = $policy !== null;
        $response = $answer['response'] ?? [];
        $showResponse = !$review || $policy['responses'];
        $r = $showResponse ? $response : [];
        $n = (int) $layout['slot'];
        $qtype = (string) $layout['qtype'];
        $v = [
            'slot' => $n,
            'qtype' => $qtype,
            'maxmark' => (float) $layout['maxmark'],
            'seq' => (int) ($answer['seq'] ?? 0),
            'answered' => Grader::isAnswered($qtype, $response),
            'text' => $parts['text'],
            'review' => $review,
            'disabled' => $review,
            'name' => "q[$n]",
        ];
        $correctOn = $review && $policy['correct'] && $question !== null;
        switch ($qtype) {
            case 'multichoice':
                $single = !empty($layout['single']);
                $chosen = $single ? (isset($r['answer']) ? [(int) $r['answer']] : []) : array_map('intval', $r['choices'] ?? []);
                $v['single'] = $single;
                $v['options'] = [];
                foreach ($layout['order'] as $pos => $i) {
                    $v['options'][] = [
                        'value' => $i,
                        'label' => self::number((string) ($parts['numbering'] ?? 'abc'), $pos),
                        'html' => $parts['answers'][$i] ?? '',
                        'checked' => in_array($i, $chosen, true),
                        'correct' => $correctOn && (float) ($question['data']['answers'][$i]['fraction'] ?? 0) > 0,
                        'feedback' => $review && $policy['feedback'] && in_array($i, $chosen, true) ? ($feedback['answers'][$i] ?? '') : '',
                    ];
                }
                break;
            case 'truefalse':
                $v['value'] = $r['answer'] ?? null;
                $i = $question !== null && $review && $policy['feedback'] ? Grader::matchedAnswer($question, $r) : null;
                $v['choice_feedback'] = $i === null ? '' : ($feedback['answers'][$i] ?? '');
                break;
            case 'shortanswer':
            case 'numerical':
                $v['value'] = (string) ($r['answer'] ?? '');
                $v['unit'] = (string) ($r['unit'] ?? '');
                $v['units'] = $parts['units'] ?? [];
                $v['showunits'] = (int) ($parts['showunits'] ?? 3);
                $i = $question !== null && $review && $policy['feedback'] ? Grader::matchedAnswer($question, $r) : null;
                $v['choice_feedback'] = $i === null ? '' : ($feedback['answers'][$i] ?? '');
                break;
            case 'matching':
                $sub = is_array($r['sub'] ?? null) ? $r['sub'] : [];
                $choices = $parts['choices'] ?? [];
                $v['rows'] = [];
                foreach ($layout['stems'] as $i) {
                    $sel = isset($sub[$i]) ? (int) $sub[$i] : null;
                    $right = $correctOn ? trim((string) ($question['data']['subquestions'][$i]['answer'] ?? '')) : null;
                    $v['rows'][] = [
                        'index' => $i,
                        'html' => $parts['stems'][$i] ?? '',
                        'selected' => $sel,
                        'options' => array_map(fn ($k) => ['value' => $k, 'text' => $choices[$k] ?? ''], $layout['choices']),
                        'ok' => $right !== null && $sel !== null ? html_entity_decode($choices[$sel] ?? '', ENT_QUOTES | ENT_HTML5) === $right : null,
                    ];
                }
                break;
            case 'essay':
                $v['value'] = (string) ($r['answer'] ?? ($review ? '' : ($parts['template'] ?? '')));
                $v['lines'] = max(5, min(40, (int) ($parts['lines'] ?? 15)));
                break;
            case 'cloze':
                $v['html'] = self::cloze($n, $parts, $layout, is_array($r['sub'] ?? null) ? $r['sub'] : [], $review,
                    $review && $policy['feedback'] ? ($feedback['cloze'] ?? []) : []);
                break;
        }
        if ($review) {
            $v['policy'] = $policy;
            $fraction = $answer['fraction'] ?? null;
            $pending = $qtype === 'essay' && ($answer['graded_by'] ?? null) === null && $v['answered'] && $fraction === null;
            $v['pending'] = $pending;
            $v['mark'] = $fraction === null ? null : (float) $answer['mark'];
            $v['state'] = match (true) {
                $qtype === 'description' => 'info',
                $pending => 'pending',
                !$v['answered'] && ($answer['graded_by'] ?? null) === null => 'unanswered',
                $fraction === null => 'pending',
                (float) $fraction >= 0.9999999 => 'correct',
                (float) $fraction > 0 => 'partial',
                default => 'incorrect',
            };
            $v['comment'] = (string) ($answer['comment'] ?? '');
            $v['right'] = $correctOn ? ($feedback['right'] ?? '') : '';
            $v['general'] = $policy['feedback'] ? ($feedback['general'] ?? '') : '';
            $v['combined'] = '';
            if ($policy['feedback'] && in_array($qtype, ['multichoice', 'matching'], true) && $fraction !== null && $v['answered']) {
                $key = (float) $fraction >= 0.9999999 ? 'correct' : ((float) $fraction > 0 ? 'partial' : 'incorrect');
                $v['combined'] = $feedback['combined'][$key] ?? '';
            }
        }
        return $v;
    }

    /** Label penomoran pilihan ganda sesuai pengaturan soal Moodle. */
    public static function number(string $style, int $pos): string
    {
        $roman = function (int $n): string {
            $map = ['m' => 1000, 'cm' => 900, 'd' => 500, 'cd' => 400, 'c' => 100, 'xc' => 90, 'l' => 50, 'xl' => 40, 'x' => 10, 'ix' => 9, 'v' => 5, 'iv' => 4, 'i' => 1];
            $s = '';
            foreach ($map as $r => $v) {
                while ($n >= $v) {
                    $s .= $r;
                    $n -= $v;
                }
            }
            return $s;
        };
        return match ($style) {
            'ABCD' => chr(65 + $pos % 26) . '.',
            '123' => ($pos + 1) . '.',
            'iii' => $roman($pos + 1) . '.',
            'IIII' => strtoupper($roman($pos + 1)) . '.',
            'none' => '',
            default => chr(97 + $pos % 26) . '.',
        };
    }

    /** Teks cloze dengan isian {#n} diganti input (nama q[slot][sub][n]). Semua teks pilihan sudah di-escape. */
    private static function cloze(int $slot, array $parts, array $layout, array $sub, bool $disabled, array $feedback): string
    {
        $e = fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $dis = $disabled ? ' disabled' : '';
        return (string) preg_replace_callback('/\{#(\d+)\}/', function (array $m) use ($slot, $parts, $layout, $sub, $dis, $e, $feedback) {
            $k = (int) $m[1];
            $def = $parts['subs'][$k] ?? null;
            if ($def === null) {
                return '';
            }
            $name = "q[$slot][sub][$k]";
            $val = $sub[$k] ?? null;
            $label = 'Isian ' . $k;
            $order = $layout['subs'][$k]['order'] ?? array_keys($def['answers']);
            $html = '';
            switch ($def['type']) {
                case 'multichoice':
                    if ((int) $def['layout'] === 0) {
                        $html = '<select class="cloze-input" name="' . $name . '" aria-label="' . $label . '"' . $dis . '><option value=""></option>';
                        foreach ($order as $i) {
                            $html .= '<option value="' . (int) $i . '"' . ($val !== null && (int) $val === (int) $i ? ' selected' : '') . '>' . $def['answers'][$i] . '</option>';
                        }
                        $html .= '</select>';
                    } else {
                        $html = '<span class="cloze-choices' . ((int) $def['layout'] === 1 ? ' cloze-v' : '') . '" role="radiogroup" aria-label="' . $label . '">';
                        foreach ($order as $i) {
                            $html .= '<label class="check"><input type="radio" name="' . $name . '" value="' . (int) $i . '"'
                                . ($val !== null && (int) $val === (int) $i ? ' checked' : '') . $dis . '> ' . $def['answers'][$i] . '</label>';
                        }
                        $html .= '</span>';
                    }
                    $chosen = $val === null ? [] : [(int) $val];
                    break;
                case 'multiresponse':
                    $vals = is_array($val) ? array_map('intval', $val) : [];
                    $html = '<span class="cloze-choices' . ((int) $def['layout'] === 1 ? ' cloze-v' : '') . '" aria-label="' . $label . '">';
                    foreach ($order as $i) {
                        $html .= '<label class="check"><input type="checkbox" name="' . $name . '[]" value="' . (int) $i . '"'
                            . (in_array((int) $i, $vals, true) ? ' checked' : '') . $dis . '> ' . $def['answers'][$i] . '</label>';
                    }
                    $html .= '</span>';
                    $chosen = $vals;
                    break;
                default:
                    $html = '<input class="cloze-input" type="text" name="' . $name . '" value="' . $e((string) ($val ?? '')) . '" aria-label="' . $label
                        . '" maxlength="255" autocomplete="off" size="' . ($def['type'] === 'numerical' ? 8 : 14) . '"' . $dis . '>';
                    $chosen = [];
            }
            $fb = array_filter(array_map(fn ($i) => $feedback[$k][$i] ?? '', $chosen));
            return $html . ($fb ? '<span class="q-feedback cloze-fb">' . implode(' ', $fb) . '</span>' : '');
        }, $parts['text']);
    }
}
