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

    /**
     * Indeks jawaban yang dipakai untuk menilai respons (untuk umpan balik per jawaban), atau null.
     * MC tunggal/truefalse: pilihan siswa; shortanswer/numerical: jawaban cocok dengan fraction terbesar.
     */
    public static function matchedAnswer(array $q, array $response): ?int
    {
        $d = $q['data'] ?? [];
        switch ($q['qtype']) {
            case 'multichoice':
                return !empty($d['single']) && isset($response['answer'], $d['answers'][(int) $response['answer']]) ? (int) $response['answer'] : null;
            case 'truefalse':
                foreach ($d['answers'] ?? [] as $i => $a) {
                    if (isset($response['answer']) && $a['text'] === $response['answer']) {
                        return $i;
                    }
                }
                return null;
            case 'shortanswer':
                $r = (string) ($response['answer'] ?? '');
                return trim($r) === '' ? null : self::bestIndex($d['answers'] ?? [], fn ($a) => ShortAnswerMatcher::matches($r, (string) $a['text'], !empty($d['usecase'])));
            case 'numerical':
                [$value] = self::numericValue($d, $response);
                return $value === null ? null : self::bestIndex($d['answers'] ?? [], fn ($a) => self::numberMatches($a, $value));
            default:
                return null;
        }
    }

    /**
     * Teks jawaban benar untuk halaman tinjauan (HTML aman).
     * @param callable(string $area, string $name):string|null $fileUrl
     */
    public static function rightAnswer(array $q, ?callable $fileUrl = null): string
    {
        $d = $q['data'] ?? [];
        $html = fn (array $a, int $i) => TextFormatter::toHtml((string) $a['text'], (string) ($a['format'] ?? 'html'),
            $fileUrl === null ? null : fn (string $n) => $fileUrl("answer:$i", $n));
        switch ($q['qtype']) {
            case 'multichoice':
                $answers = $d['answers'] ?? [];
                $max = $answers === [] ? 0 : max(array_map(fn ($a) => (float) $a['fraction'], $answers));
                $right = array_filter($answers, fn ($a) => !empty($d['single']) ? (float) $a['fraction'] == $max && $max > 0 : (float) $a['fraction'] > 0);
                return implode(', ', array_map($html, $right, array_keys($right)));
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
                    $items[] = '<li>' . TextFormatter::toHtml((string) $s['text']['text'], (string) ($s['text']['format'] ?? 'html'),
                        $fileUrl === null ? null : fn (string $n) => $fileUrl("subquestion:$i", $n)) . ' → ' . self::e(trim((string) $s['answer'])) . '</li>';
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
        $i = self::bestIndex($answers, fn ($a) => ShortAnswerMatcher::matches($response, (string) $a['text'], $usecase));
        return $i === null ? 0.0 : max(0.0, (float) $answers[$i]['fraction']);
    }

    private static function numerical(array $d, array $r): float
    {
        [$value, $unitOk] = self::numericValue($d, $r);
        if ($value === null) {
            return 0.0;
        }
        $f = self::numberFraction($d['answers'] ?? [], $value);
        $type = (int) ($d['unitgradingtype'] ?? 0);
        if (!$unitOk && $type !== 0) {
            $p = (float) ($d['unitpenalty'] ?? 0);
            $f = $type === 1 ? $f * (1 - $p) : $f - $p;
        }
        return max(0.0, $f);
    }

    /** @return array{0:?float,1:bool} [nilai dalam satuan dasar, satuan dikenali] */
    private static function numericValue(array $d, array $r): array
    {
        $answer = trim((string) ($r['answer'] ?? ''));
        $unit = trim((string) ($r['unit'] ?? ''));
        if ($unit === '' && preg_match('/^([+-]?[\d.,]++(?:[eE][+-]?\d+)?+)\s*([^\d\s.,+-].*)$/u', $answer, $m)) {
            [$answer, $unit] = [$m[1], trim($m[2])];
        }
        $value = NumberParser::parse($answer);
        if ($value === null) {
            return [null, false];
        }
        $units = $d['units'] ?? [];
        foreach ($units as $u) {
            if ($unit !== '' && $u['unit'] === $unit) {
                return [$value / (float) $u['multiplier'], true];
            }
        }
        return [$value, $units === []];
    }

    private static function numberMatches(array $a, float $value): bool
    {
        if ($a['text'] === '*') {
            return true;
        }
        $key = (float) $a['text'];
        return abs($value - $key) <= (float) ($a['tolerance'] ?? 0) + 1e-9 * max(1.0, abs($key));
    }

    private static function numberFraction(array $answers, float $value): float
    {
        $i = self::bestIndex($answers, fn ($a) => self::numberMatches($a, $value));
        return $i === null ? 0.0 : (float) $answers[$i]['fraction'];
    }

    /** Indeks jawaban cocok dengan fraction terbesar. */
    private static function bestIndex(array $answers, callable $matches): ?int
    {
        $best = null;
        foreach ($answers as $i => $a) {
            if ($matches($a) && ($best === null || (float) $a['fraction'] > (float) $answers[$best]['fraction'])) {
                $best = $i;
            }
        }
        return $best;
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
