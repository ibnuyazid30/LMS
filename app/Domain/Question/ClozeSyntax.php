<?php
declare(strict_types=1);

namespace App\Domain\Question;

/**
 * Sintaks soal cloze (multianswer) Moodle: {bobot:TIPE:=benar#umpan balik~%50%sebagian~salah}.
 * parse() mengganti tiap subsoal dengan penanda {#n}; build() melakukan kebalikannya.
 */
final class ClozeSyntax
{
    /** kode => [tipe, layout (0 dropdown, 1 vertikal, 2 horizontal), acak, case-sensitive] */
    private const CODES = [
        'SHORTANSWER' => ['shortanswer', 0, false, false], 'SA' => ['shortanswer', 0, false, false], 'MW' => ['shortanswer', 0, false, false],
        'SHORTANSWER_C' => ['shortanswer', 0, false, true], 'SAC' => ['shortanswer', 0, false, true], 'MWC' => ['shortanswer', 0, false, true],
        'NUMERICAL' => ['numerical', 0, false, false], 'NM' => ['numerical', 0, false, false],
        'MULTICHOICE' => ['multichoice', 0, false, false], 'MC' => ['multichoice', 0, false, false],
        'MULTICHOICE_V' => ['multichoice', 1, false, false], 'MCV' => ['multichoice', 1, false, false],
        'MULTICHOICE_H' => ['multichoice', 2, false, false], 'MCH' => ['multichoice', 2, false, false],
        'MULTICHOICE_S' => ['multichoice', 0, true, false], 'MCS' => ['multichoice', 0, true, false],
        'MULTICHOICE_VS' => ['multichoice', 1, true, false], 'MCVS' => ['multichoice', 1, true, false],
        'MULTICHOICE_HS' => ['multichoice', 2, true, false], 'MCHS' => ['multichoice', 2, true, false],
        'MULTIRESPONSE' => ['multiresponse', 1, false, false], 'MR' => ['multiresponse', 1, false, false],
        'MULTIRESPONSE_H' => ['multiresponse', 2, false, false], 'MRH' => ['multiresponse', 2, false, false],
        'MULTIRESPONSE_S' => ['multiresponse', 1, true, false], 'MRS' => ['multiresponse', 1, true, false],
        'MULTIRESPONSE_HS' => ['multiresponse', 2, true, false], 'MRHS' => ['multiresponse', 2, true, false],
    ];

    /** @return array{text:string, subquestions:list<array<string,mixed>>} */
    public static function parse(string $text): array
    {
        $subs = [];
        $out = preg_replace_callback(self::regex(), function (array $m) use (&$subs) {
            [$type, $layout, $shuffle, $usecase] = self::CODES[$m[2]];
            $answers = [];
            foreach (self::split($m[3], '~') as $raw) {
                $answers[] = self::answer($raw, $type === 'numerical');
            }
            $subs[] = [
                'type' => $type,
                'weight' => $m[1] === '' ? 1 : (int) $m[1],
                'usecase' => $usecase,
                'layout' => $layout,
                'shuffle' => $shuffle,
                'answers' => $answers,
            ];
            return '{#' . count($subs) . '}';
        }, $text);
        return ['text' => (string) $out, 'subquestions' => $subs];
    }

    /** @param list<array<string,mixed>> $subquestions */
    public static function build(string $text, array $subquestions): string
    {
        return (string) preg_replace_callback('/\{#(\d+)\}/', function (array $m) use ($subquestions) {
            $sq = $subquestions[(int) $m[1] - 1] ?? null;
            if ($sq === null) {
                return $m[0];
            }
            $parts = [];
            foreach ($sq['answers'] as $a) {
                $f = (float) $a['fraction'];
                $prefix = $f == 1.0 ? '=' : ($f == 0.0 ? '' : '%' . Fraction::toPercent($f) . '%');
                $body = self::escape((string) $a['text']);
                if ($sq['type'] === 'numerical' && (float) ($a['tolerance'] ?? 0) != 0.0) {
                    $body .= ':' . self::num((float) $a['tolerance']);
                }
                if ((string) $a['feedback'] !== '') {
                    $body .= '#' . self::escape((string) $a['feedback']);
                }
                $parts[] = $prefix . $body;
            }
            return '{' . (int) $sq['weight'] . ':' . self::code($sq) . ':' . implode('~', $parts) . '}';
        }, $text);
    }

    private static function code(array $sq): string
    {
        return match ($sq['type']) {
            'shortanswer' => $sq['usecase'] ? 'SHORTANSWER_C' : 'SHORTANSWER',
            'numerical' => 'NUMERICAL',
            'multichoice' => ['MULTICHOICE', 'MULTICHOICE_V', 'MULTICHOICE_H'][(int) $sq['layout']] . ($sq['shuffle'] ? ['_S', 'S', 'S'][(int) $sq['layout']] : ''),
            'multiresponse' => ((int) $sq['layout'] === 2 ? 'MULTIRESPONSE_H' : 'MULTIRESPONSE') . ($sq['shuffle'] ? ((int) $sq['layout'] === 2 ? 'S' : '_S') : ''),
            default => throw new \DomainException('Tipe subsoal cloze tidak dikenal: ' . $sq['type']),
        };
    }

    private static function regex(): string
    {
        static $re = null;
        if ($re === null) {
            $codes = array_keys(self::CODES);
            usort($codes, fn ($a, $b) => strlen($b) <=> strlen($a));
            $re = '/\{(\d*):(' . implode('|', $codes) . '):((?:\\\\.|[^\\\\}])*)\}/s';
        }
        return $re;
    }

    /** @return array<string,mixed> */
    private static function answer(string $raw, bool $numerical): array
    {
        $fraction = 0.0;
        if (str_starts_with($raw, '=')) {
            $fraction = 1.0;
            $raw = substr($raw, 1);
        } elseif (preg_match('/^%(-?\d+(?:\.\d+)?)%/', $raw, $m)) {
            $fraction = Fraction::fromPercent($m[1]);
            $raw = substr($raw, strlen($m[0]));
        }
        $pieces = self::split($raw, '#', 2);
        $text = $pieces[0];
        $answer = ['text' => '', 'fraction' => $fraction, 'feedback' => self::unescape($pieces[1] ?? '')];
        if ($numerical) {
            $tol = 0.0;
            $pos = strrpos($text, ':');
            if ($pos !== false && is_numeric(substr($text, $pos + 1))) {
                $tol = (float) substr($text, $pos + 1);
                $text = substr($text, 0, $pos);
            }
            $answer['text'] = trim(self::unescape($text));
            $answer['tolerance'] = $tol;
            return $answer;
        }
        $answer['text'] = self::unescape($text);
        return $answer;
    }

    /** Pisah pada pemisah yang tidak di-escape; escape tetap utuh. @return list<string> */
    private static function split(string $s, string $sep, int $limit = PHP_INT_MAX): array
    {
        $parts = [];
        $cur = '';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '\\' && $i + 1 < $len) {
                $cur .= $c . $s[++$i];
            } elseif ($c === $sep && count($parts) < $limit - 1) {
                $parts[] = $cur;
                $cur = '';
            } else {
                $cur .= $c;
            }
        }
        $parts[] = $cur;
        return $parts;
    }

    private static function unescape(string $s): string
    {
        return (string) preg_replace('/\\\\(.)/s', '$1', $s);
    }

    private static function escape(string $s): string
    {
        return strtr($s, ['\\' => '\\\\', '}' => '\}', '~' => '\~', '#' => '\#']);
    }

    private static function num(float $f): string
    {
        return rtrim(rtrim(sprintf('%.7F', $f), '0'), '.');
    }
}
