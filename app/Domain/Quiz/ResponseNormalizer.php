<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

/**
 * Mengubah masukan siswa (form/JSON) menjadi bentuk respons kanonik yang disimpan di attempt_answers.
 * Apa pun yang tidak dikenal dibuang; input kosong menjadi [] (= belum dijawab).
 */
final class ResponseNormalizer
{
    public const TEXT_MAX = 255;
    public const ESSAY_MAX_BYTES = 100000;

    /** @param array<string,mixed> $slot slot layout attempt (qtype, single, order, stems, choices, subs) */
    public static function normalize(string $qtype, mixed $raw, array $slot): array
    {
        if (!is_array($raw)) {
            return [];
        }
        switch ($qtype) {
            case 'multichoice':
                $order = array_map('intval', $slot['order'] ?? []);
                if (!empty($slot['single'])) {
                    $i = self::index($raw['answer'] ?? null);
                    return $i !== null && in_array($i, $order, true) ? ['answer' => $i] : [];
                }
                $choices = self::indexList($raw['choices'] ?? null, $order);
                return $choices === [] ? [] : ['choices' => $choices];
            case 'truefalse':
                $a = $raw['answer'] ?? null;
                return $a === 'true' || $a === 'false' ? ['answer' => $a] : [];
            case 'shortanswer':
                $a = self::text($raw['answer'] ?? null);
                return $a === '' ? [] : ['answer' => $a];
            case 'numerical':
                $a = self::text($raw['answer'] ?? null);
                if ($a === '') {
                    return [];
                }
                $unit = mb_substr(self::text($raw['unit'] ?? null), 0, 50);
                return $unit === '' ? ['answer' => $a] : ['answer' => $a, 'unit' => $unit];
            case 'essay':
                $a = is_string($raw['answer'] ?? null) ? $raw['answer'] : '';
                if (trim(strip_tags($a, '<img>')) === '') {
                    return [];
                }
                return ['answer' => mb_strcut($a, 0, self::ESSAY_MAX_BYTES, 'UTF-8')];
            case 'matching':
                $stems = array_map('intval', $slot['stems'] ?? []);
                $choices = array_map('intval', $slot['choices'] ?? []);
                $out = [];
                foreach (is_array($raw['sub'] ?? null) ? $raw['sub'] : [] as $k => $v) {
                    $k = self::index($k);
                    $v = self::index($v);
                    if ($k !== null && $v !== null && in_array($k, $stems, true) && in_array($v, $choices, true)) {
                        $out[$k] = $v;
                    }
                }
                ksort($out);
                return $out === [] ? [] : ['sub' => $out];
            case 'cloze':
                $out = [];
                $subs = $slot['subs'] ?? [];
                foreach (is_array($raw['sub'] ?? null) ? $raw['sub'] : [] as $n => $v) {
                    $n = self::index($n);
                    $def = $n === null ? null : ($subs[$n] ?? null);
                    if ($def === null) {
                        continue;
                    }
                    $range = range(0, max(0, (int) ($def['count'] ?? 0) - 1));
                    $val = match ($def['type']) {
                        'multichoice' => (($i = self::index($v)) !== null && $i < (int) ($def['count'] ?? 0)) ? $i : null,
                        'multiresponse' => self::indexList($v, (int) ($def['count'] ?? 0) > 0 ? $range : []) ?: null,
                        default => self::text($v) === '' ? null : self::text($v),
                    };
                    if ($val !== null) {
                        $out[$n] = $val;
                    }
                }
                ksort($out);
                return $out === [] ? [] : ['sub' => $out];
            default:
                return [];
        }
    }

    private static function index(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v >= 0 ? $v : null;
        }
        return is_string($v) && preg_match('/^\d{1,6}$/', $v) ? (int) $v : null;
    }

    /** @param list<int> $allowed @return list<int> unik, terurut */
    private static function indexList(mixed $v, array $allowed): array
    {
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $x) {
            $i = self::index($x);
            if ($i !== null && in_array($i, $allowed, true)) {
                $out[$i] = $i;
            }
        }
        sort($out);
        return array_values($out);
    }

    private static function text(mixed $v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? mb_substr(trim((string) $v), 0, self::TEXT_MAX) : '';
    }
}
