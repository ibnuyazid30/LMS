<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

use App\Domain\Question\Fraction;
use App\Domain\Question\TextFormatter;

abstract class AbstractType implements QuestionType
{
    protected const DEFAULT_PENALTY = 0.3333333;
    protected const DEFAULT_GRADE = 1.0;

    /** @return array<string,mixed> */
    abstract protected function defaultData(): array;

    /** @return array<string,mixed> */
    abstract protected function dataFromForm(array $in): array;

    /** @return array<string,string> */
    abstract protected function validateData(array $q): array;

    public function defaults(): array
    {
        return [
            'qtype' => $this->qtype(),
            'name' => '',
            'questiontext' => '',
            'questiontextformat' => 'html',
            'generalfeedback' => '',
            'generalfeedbackformat' => 'html',
            'defaultgrade' => static::DEFAULT_GRADE,
            'penalty' => static::DEFAULT_PENALTY,
            'hidden' => false,
            'idnumber' => '',
            'data' => $this->defaultData(),
            'files' => [],
        ];
    }

    public function fromForm(array $in): array
    {
        $q = $this->defaults();
        $q['name'] = mb_substr(self::str($in, 'name'), 0, 255);
        $q['questiontextformat'] = self::format($in, 'questiontextformat');
        $q['questiontext'] = self::formText(self::raw($in, 'questiontext'), $q['questiontextformat']);
        $q['generalfeedbackformat'] = self::format($in, 'generalfeedbackformat');
        $q['generalfeedback'] = self::formText(self::raw($in, 'generalfeedback'), $q['generalfeedbackformat']);
        $q['defaultgrade'] = self::number($in['defaultgrade'] ?? null, static::DEFAULT_GRADE);
        $q['penalty'] = self::number($in['penalty'] ?? null, static::DEFAULT_PENALTY);
        $q['idnumber'] = mb_substr(self::str($in, 'idnumber'), 0, 100);
        $q['data'] = $this->dataFromForm($in);
        return $this->adjust($q);
    }

    public function validate(array $q): array
    {
        $e = [];
        if (trim((string) $q['name']) === '') {
            $e['name'] = 'Nama soal wajib diisi.';
        }
        if (trim(strip_tags((string) $q['questiontext'], '<img>')) === '') {
            $e['questiontext'] = 'Teks soal wajib diisi.';
        }
        if (!is_finite($q['defaultgrade']) || $q['defaultgrade'] < 0) {
            $e['defaultgrade'] = 'Nilai default harus berupa angka ≥ 0.';
        }
        if (!is_finite($q['penalty']) || $q['penalty'] < 0 || $q['penalty'] > 1) {
            $e['penalty'] = 'Penalti harus antara 0 dan 1.';
        }
        return $e + $this->validateData($q);
    }

    /** Penyesuaian akhir per tipe (mis. nilai tetap). */
    protected function adjust(array $q): array
    {
        return $q;
    }

    // ---------------------------------------------------------------- helper

    protected static function raw(array $in, string $key): string
    {
        $v = $in[$key] ?? '';
        return is_scalar($v) ? str_replace("\r\n", "\n", (string) $v) : '';
    }

    protected static function str(array $in, string $key): string
    {
        return trim(self::raw($in, $key));
    }

    protected static function bool(array $in, string $key): bool
    {
        return !empty($in[$key]) && $in[$key] !== '0';
    }

    protected static function format(array $in, string $key): string
    {
        $f = self::str($in, $key);
        return in_array($f, ['html', 'moodle_auto_format', 'plain_text', 'markdown'], true) ? $f : 'html';
    }

    /** Teks polos dari textarea (format html) diubah menjadi HTML yang aman. */
    protected static function formText(string $s, string $format = 'html'): string
    {
        $s = trim($s);
        if ($s === '' || $format !== 'html' || TextFormatter::looksLikeHtml($s)) {
            return $s;
        }
        return nl2br(htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
    }

    /** @return array{text:string,format:string} */
    protected static function textField(array $in, string $key): array
    {
        return ['text' => self::formText(self::raw($in, $key)), 'format' => 'html'];
    }

    protected static function number(mixed $v, float $default): float
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return $default;
        }
        $n = self::normalizeNumber((string) $v);
        return is_numeric($n) ? (float) $n : NAN;
    }

    /** "3,14" → "3.14" (koma desimal Indonesia), selain itu apa adanya. */
    protected static function normalizeNumber(string $v): string
    {
        $v = trim($v);
        return str_contains($v, ',') && !str_contains($v, '.') ? str_replace(',', '.', $v) : $v;
    }

    protected static function fraction(mixed $v): float
    {
        try {
            return Fraction::fromPercent(is_scalar($v) && trim((string) $v) !== '' ? (string) $v : '0');
        } catch (\DomainException) {
            return NAN;
        }
    }

    /** @return list<array<string,mixed>> baris form (abaikan non-array) */
    protected static function rows(array $in, string $key): array
    {
        $rows = $in[$key] ?? [];
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /** @param list<array{fraction:float}> $answers */
    protected static function badFraction(array $answers): bool
    {
        foreach ($answers as $a) {
            if (!is_finite($a['fraction']) || $a['fraction'] < -1 || $a['fraction'] > 1) {
                return true;
            }
        }
        return false;
    }

    protected static function maxFraction(array $answers): float
    {
        return $answers ? max(array_column($answers, 'fraction')) : 0.0;
    }

    /** @return array{text:string,format:string} */
    protected static function emptyText(): array
    {
        return ['text' => '', 'format' => 'html'];
    }
}
