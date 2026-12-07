<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Domain\Question\TextFormatter;

/**
 * Penilaian otomatis (murni). Masukan: soal kanonik (QuestionService::load) dan respons ternormalisasi
 * (lihat ResponseNormalizer). Keluaran: fraction 0..1 (MC tunggal boleh negatif), null = dinilai manual.
 */
final class Grader
{
    public static function grade(array $q, array $response): ?float
    {
        $d = $q['data'] ?? [];
        $f = match ($q['qtype']) {
            'multichoice' => !empty($d['single'])
                ? (isset($response['answer']) ? (float) ($d['answers'][(int) $response['answer']]['fraction'] ?? 0) : 0.0)
                : self::clamp(self::sumChoices($d['answers'] ?? [], $response['choices'] ?? [])),
            'truefalse' => self::truefalse($d, $response),
            'shortanswer' => self::shortanswer($d['answers'] ?? [], (string) ($response['answer'] ?? ''), !empty($d['usecase'])),
            'numerical' => self::numerical($d, $response),
            'matching' => self::matching($q, $response),
            'cloze' => self::cloze($d['subquestions'] ?? [], $response['sub'] ?? []),
            default => null,
        };
        return $f === null ? null : round($f, 7);
    }

    public static function isAnswered(string $qtype, array $response): bool
    {
        return match ($qtype) {
            'multichoice' => isset($response['answer']) || !empty($response['choices']),
            'truefalse', 'shortanswer', 'numerical', 'essay' => trim((string) ($response['answer'] ?? '')) !== '',
            'matching', 'cloze' => !empty($response['sub']),
            default => false,
        };
    }

    /** @return list<string> jawaban unik (pilihan dropdown) menurut urutan kemunculan */
    public static function matchingChoices(array $q): array
    {
        $out = [];
        foreach ($q['data']['subquestions'] ?? [] as $s) {
            $a = trim((string) $s['answer']);
            if ($a !== '' && !in_array($a, $out, true)) {
                $out[] = $a;
            }
        }
        return $out;
    }

    /** @return list<int> indeks asli subquestion yang punya teks (yang lain hanya pengecoh) */
    public static function matchingStems(array $q): array
    {
        $out = [];
        foreach ($q['data']['subquestions'] ?? [] as $i => $s) {
            if (trim(strip_tags((string) ($s['text']['text'] ?? ''), '<img>')) !== '') {
                $out[] = $i;
            }
        }
        return $out;
    }

    /** Teks jawaban benar untuk halaman tinjauan (HTML aman). */
    public static function rightAnswer(array $q, ?callable $fileUrl = null): string
    {
        $d = $q['data'] ?? [];
        $html = fn (array $a) => TextFormatter::toHtml((string) $a['text'], (string) ($a['format'] ?? 'html'), $fileUrl);
        switch ($q['qtype']) {
            case 'multichoice':
                $answers = $d['answers'] ?? [];
                $max = $answers === [] ? 0 : max(array_map(fn ($a) => (float) $a['fraction'], $answers));
                $right = array_filter($answers, fn ($a) => !empty($d['single']) ? (float) $a['fraction'] == $max && $max > 0 : (float) $a['fraction'] > 0);
                return implode(', ', array_map($html, $right));
            case 'truefalse':
                return (float) ($d['answers'][0]['fraction'] ?? 0) == 1.0 ? 'Benar' : 'Salah';
            case 'shortanswer':
                return self::e((string) (self::best($d['answers'] ?? [])['text'] ?? ''));
            case 'numerical':
                $best = self::best($d['answers'] ?? []);
                $unit = '';
                foreach ($d['units'] ?? [] as $u) {
                    if ((float) $u['multiplier'] == 1.0) {
                        $unit = ' ' . $u['unit'];
                        break;
                    }
                }
                return self::e((string) ($best['text'] ?? '') . $unit);
            case 'matching':
                $items = [];
                foreach (self::matchingStems($q) as $i) {
                    $s = $d['subquestions'][$i];
                    $items[] = '<li>' . TextFormatter::toHtml((string) $s['text']['text'], (string) ($s['text']['format'] ?? 'html'), $fileUrl) . ' → ' . self::e(trim((string) $s['answer'])) . '</li>';
                }
                return '<ul>' . implode('', $items) . '</ul>';
            case 'cloze':
                $parts = [];
                foreach ($d['subquestions'] ?? [] as $sq) {
                    $parts[] = $sq['type'] === 'multiresponse'
                        ? implode(', ', array_map(fn ($a) => self::e((string) $a['text']), array_filter($sq['answers'], fn ($a) => (float) $a['fraction'] > 0)))
                        : self::e((string) (self::best($sq['answers'])['text'] ?? ''));
                }
                return implode('; ', $parts);
            default:
                return '';
        }
    }

    // ------------------------------------------------------------------

    private static function truefalse(array $d, array $r): float
    {
        foreach ($d['answers'] ?? [] as $a) {
            if (isset($r['answer']) && $a['text'] === $r['answer']) {
                return (float) $a['fraction'];
            }
        }
        return 0.0;
    }

    /** Fraction terbesar di antara jawaban yang cocok (bukan yang pertama cocok). */
    private static function shortanswer(array $answers, string $response, bool $usecase): float
    {
        if (trim($response) === '') {
            return 0.0;
        }
        $best = null;
        foreach ($answers as $a) {
            if (ShortAnswerMatcher::matches($response, (string) $a['text'], $usecase)) {
                $best = max($best ?? -INF, (float) $a['fraction']);
            }
        }
        return max(0.0, $best ?? 0.0);
    }

    private static function numerical(array $d, array $r): float
    {
        $answer = trim((string) ($r['answer'] ?? ''));
        $unit = trim((string) ($r['unit'] ?? ''));
        if ($unit === '' && preg_match('/^([+-]?[\d.,]++(?:[eE][+-]?\d+)?+)\s*([^\d\s.,+-].*)$/u', $answer, $m)) {
            [$answer, $unit] = [$m[1], trim($m[2])];
        }
        $value = NumberParser::parse($answer);
        if ($value === null) {
            return 0.0;
        }
        $units = $d['units'] ?? [];
        $unitOk = $units === [];
        foreach ($units as $u) {
            if ($unit !== '' && $u['unit'] === $unit) {
                $value /= (float) $u['multiplier'];
                $unitOk = true;
                break;
            }
        }
        $f = self::numberFraction($d['answers'] ?? [], $value);
        $type = (int) ($d['unitgradingtype'] ?? 0);
        if (!$unitOk && $type !== 0) {
            $p = (float) ($d['unitpenalty'] ?? 0);
            $f = $type === 1 ? $f * (1 - $p) : $f - $p;
        }
        return max(0.0, $f);
    }

    private static function numberFraction(array $answers, float $value): float
    {
        $best = null;
        foreach ($answers as $a) {
            if ($a['text'] === '*') {
                $ok = true;
            } else {
                $key = (float) $a['text'];
                $ok = abs($value - $key) <= (float) ($a['tolerance'] ?? 0) + 1e-9 * max(1.0, abs($key));
            }
            if ($ok) {
                $best = max($best ?? -INF, (float) $a['fraction']);
            }
        }
        return $best ?? 0.0;
    }

    private static function matching(array $q, array $r): float
    {
        $stems = self::matchingStems($q);
        if ($stems === []) {
            return 0.0;
        }
        $choices = self::matchingChoices($q);
        $sub = is_array($r['sub'] ?? null) ? $r['sub'] : [];
        $right = 0;
        foreach ($stems as $i) {
            if (isset($sub[$i]) && ($choices[(int) $sub[$i]] ?? null) === trim((string) $q['data']['subquestions'][$i]['answer'])) {
                $right++;
            }
        }
        return $right / count($stems);
    }

    private static function cloze(array $subs, mixed $resp): float
    {
        $resp = is_array($resp) ? $resp : [];
        $total = 0.0;
        $got = 0.0;
        foreach ($subs as $i => $sq) {
            $w = (float) $sq['weight'];
            $total += $w;
            $r = $resp[$i + 1] ?? null;
            if ($r === null) {
                continue;
            }
            $f = match ($sq['type']) {
                'shortanswer' => self::shortanswer($sq['answers'], (string) $r, !empty($sq['usecase'])),
                'numerical' => ($v = NumberParser::parse((string) $r)) === null ? 0.0 : self::numberFraction($sq['answers'], $v),
                'multichoice' => (float) ($sq['answers'][(int) $r]['fraction'] ?? 0),
                'multiresponse' => self::sumChoices($sq['answers'], is_array($r) ? $r : []),
                default => 0.0,
            };
            $got += $w * self::clamp($f);
        }
        return $total > 0 ? $got / $total : 0.0;
    }

    private static function sumChoices(array $answers, mixed $choices): float
    {
        $sum = 0.0;
        foreach (is_array($choices) ? array_unique(array_map('intval', $choices)) : [] as $c) {
            $sum += (float) ($answers[$c]['fraction'] ?? 0);
        }
        return $sum;
    }

    private static function clamp(float $f): float
    {
        return max(0.0, min(1.0, $f));
    }

    private static function best(array $answers): ?array
    {
        $best = null;
        foreach ($answers as $a) {
            if ($best === null || (float) $a['fraction'] > (float) $best['fraction']) {
                $best = $a;
            }
        }
        return $best;
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
