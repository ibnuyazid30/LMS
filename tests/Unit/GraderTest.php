<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Quiz\Grader;
use App\Domain\Quiz\NumberParser;
use App\Domain\Quiz\ShortAnswerMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraderTest extends TestCase
{
    private static function a(string $text, float $fraction, array $extra = []): array
    {
        return ['text' => $text, 'format' => 'html', 'fraction' => $fraction, 'feedback' => ['text' => '', 'format' => 'html']] + $extra;
    }

    private static function q(string $qtype, array $data, string $text = 'Soal'): array
    {
        return ['qtype' => $qtype, 'questiontext' => $text, 'questiontextformat' => 'html', 'data' => $data];
    }

    private static function mc(bool $single, array $fractions): array
    {
        $answers = [];
        foreach ($fractions as $i => $f) {
            $answers[] = self::a('Pilihan ' . chr(65 + $i), $f);
        }
        return self::q('multichoice', ['single' => $single, 'answers' => $answers]);
    }

    private static function sa(array $answers, bool $usecase = false): array
    {
        return self::q('shortanswer', ['usecase' => $usecase, 'answers' => array_map(fn ($p) => self::a($p[0], $p[1]), $answers)]);
    }

    private static function num(array $answers, array $units = [], int $ugt = 0, float $penalty = 0.1): array
    {
        return self::q('numerical', [
            'answers' => array_map(fn ($p) => self::a($p[0], $p[1], ['tolerance' => $p[2]]), $answers),
            'units' => array_map(fn ($u) => ['unit' => $u[0], 'multiplier' => $u[1]], $units),
            'unitgradingtype' => $ugt, 'unitpenalty' => $penalty,
        ]);
    }

    private static function matching(): array
    {
        return self::q('matching', ['subquestions' => [
            ['text' => ['text' => 'Jakarta', 'format' => 'html'], 'answer' => 'Indonesia'],
            ['text' => ['text' => 'Tokyo', 'format' => 'html'], 'answer' => 'Jepang'],
            ['text' => ['text' => 'Bangkok', 'format' => 'html'], 'answer' => 'Thailand'],
            ['text' => ['text' => '', 'format' => 'html'], 'answer' => 'Malaysia'],
        ]]);
    }

    private static function cloze(): array
    {
        return self::q('cloze', ['subquestions' => [
            ['type' => 'shortanswer', 'weight' => 1, 'usecase' => false, 'layout' => 0, 'shuffle' => false, 'answers' => [['text' => 'Jakarta', 'fraction' => 1.0, 'feedback' => '']]],
            ['type' => 'numerical', 'weight' => 2, 'usecase' => false, 'layout' => 0, 'shuffle' => false, 'answers' => [['text' => '10', 'fraction' => 1.0, 'feedback' => '', 'tolerance' => 0.5]]],
            ['type' => 'multiresponse', 'weight' => 1, 'usecase' => false, 'layout' => 1, 'shuffle' => false, 'answers' => [
                ['text' => 'a', 'fraction' => 0.5, 'feedback' => ''], ['text' => 'b', 'fraction' => 0.5, 'feedback' => ''], ['text' => 'c', 'fraction' => -1.0, 'feedback' => '']]],
            ['type' => 'multichoice', 'weight' => 1, 'usecase' => false, 'layout' => 0, 'shuffle' => false, 'answers' => [
                ['text' => 'x', 'fraction' => 0.0, 'feedback' => ''], ['text' => 'y', 'fraction' => 1.0, 'feedback' => '']]],
        ]], 'Ibu kota {#1}, angka {#2}, pilih {#3} {#4}');
    }

    public static function cases(): array
    {
        $tf = self::q('truefalse', ['answers' => [self::a('true', 0.0), self::a('false', 1.0)]]);
        return [
            'mc tunggal benar' => [self::mc(true, [1.0, 0.0, -0.5]), ['answer' => 0], 1.0],
            'mc tunggal negatif' => [self::mc(true, [1.0, 0.0, -0.5]), ['answer' => 2], -0.5],
            'mc tunggal kosong' => [self::mc(true, [1.0, 0.0, -0.5]), [], 0.0],
            'mc banyak dua benar' => [self::mc(false, [0.5, 0.5, -1.0]), ['choices' => [0, 1]], 1.0],
            'mc banyak dijepit' => [self::mc(false, [0.5, 0.5, -1.0]), ['choices' => [0, 2]], 0.0],
            'mc banyak sepertiga' => [self::mc(false, [0.3333333, 0.3333333, 0.3333333]), ['choices' => [0, 1, 2]], 1.0],
            'tf benar' => [$tf, ['answer' => 'false'], 1.0],
            'tf salah' => [$tf, ['answer' => 'true'], 0.0],
            'sa tak peka huruf' => [self::sa([['Jakarta', 1.0]]), ['answer' => 'jakarta'], 1.0],
            'sa peka huruf' => [self::sa([['Jakarta', 1.0]], true), ['answer' => 'jakarta'], 0.0],
            'sa wildcard' => [self::sa([['*karta', 1.0]]), ['answer' => 'Jakarta'], 1.0],
            'sa fraction terbesar' => [self::sa([['*', 0.0], ['Jakarta', 1.0]]), ['answer' => 'Jakarta'], 1.0],
            'sa spasi' => [self::sa([['Jakarta', 1.0]]), ['answer' => '  Jakarta  '], 1.0],
            'num koma' => [self::num([['3.14', 1.0, 0.01]]), ['answer' => '3,15'], 1.0],
            'num di luar toleransi' => [self::num([['3.14', 1.0, 0.01]]), ['answer' => '3.16'], 0.0],
            'num bukan angka' => [self::num([['3.14', 1.0, 0.01]]), ['answer' => 'abc'], 0.0],
            'num eksponen' => [self::num([['100', 1.0, 0.0]]), ['answer' => '1e2'], 1.0],
            'num terbesar yang cocok' => [self::num([['10', 0.5, 2.0], ['10', 1.0, 0.1]]), ['answer' => '10.05'], 1.0],
            'num hanya yang lebar cocok' => [self::num([['10', 0.5, 2.0], ['10', 1.0, 0.1]]), ['answer' => '11'], 0.5],
            'num satuan cm' => [self::num([['2', 1.0, 0.0]], [['m', 1.0], ['cm', 100.0]]), ['answer' => '200', 'unit' => 'cm'], 1.0],
            'num satuan menyatu' => [self::num([['2', 1.0, 0.0]], [['m', 1.0], ['cm', 100.0]]), ['answer' => '200 cm'], 1.0],
            'num satuan salah tipe 1' => [self::num([['2', 1.0, 0.0]], [['m', 1.0]], 1, 0.1), ['answer' => '2', 'unit' => 'km'], 0.9],
            'num satuan salah tipe 2' => [self::num([['2', 0.5, 0.0]], [['m', 1.0]], 2, 0.1), ['answer' => '2', 'unit' => 'km'], 0.4],
            'num satuan salah tipe 1 sebagian' => [self::num([['2', 0.5, 0.0]], [['m', 1.0]], 1, 0.1), ['answer' => '2', 'unit' => 'km'], 0.45],
            'matching 2 dari 3' => [self::matching(), ['sub' => [0 => 0, 1 => 1, 2 => 3]], 0.6666667],
            'cloze isian 1 benar saja' => [self::q('cloze', ['subquestions' => array_slice(self::cloze()['data']['subquestions'], 0, 2)]), ['sub' => [1 => 'jakarta', 2 => '99']], 0.3333333],
            'cloze multiresponse dijepit' => [self::cloze(), ['sub' => [3 => [0, 2]]], 0.0],
            'cloze numerical toleransi' => [self::cloze(), ['sub' => [2 => '10,4']], 0.4],
            'cloze semua benar' => [self::cloze(), ['sub' => [1 => 'Jakarta', 2 => '10', 3 => [0, 1], 4 => 1]], 1.0],
        ];
    }

    #[DataProvider('cases')]
    public function test_grade(array $q, array $response, float $expected): void
    {
        self::assertEqualsWithDelta($expected, Grader::grade($q, $response), 0.0000001);
    }

    public function test_manual_types_return_null(): void
    {
        self::assertNull(Grader::grade(self::q('essay', []), ['answer' => 'teks']));
        self::assertNull(Grader::grade(self::q('description', []), []));
    }

    public function test_is_answered(): void
    {
        self::assertFalse(Grader::isAnswered('multichoice', []));
        self::assertTrue(Grader::isAnswered('multichoice', ['answer' => 0]));
        self::assertFalse(Grader::isAnswered('multichoice', ['choices' => []]));
        self::assertTrue(Grader::isAnswered('cloze', ['sub' => [2 => '1']]));
        self::assertFalse(Grader::isAnswered('essay', ['answer' => '']));
        self::assertFalse(Grader::isAnswered('description', []));
    }

    public function test_matching_choices_unique_in_order(): void
    {
        $q = self::matching();
        $q['data']['subquestions'][] = ['text' => ['text' => 'Surabaya', 'format' => 'html'], 'answer' => 'Indonesia'];
        self::assertSame(['Indonesia', 'Jepang', 'Thailand', 'Malaysia'], Grader::matchingChoices($q));
    }

    public function test_right_answer_text(): void
    {
        self::assertSame('Pilihan A', Grader::rightAnswer(self::mc(true, [1.0, 0.0])));
        self::assertSame('Pilihan A, Pilihan B', Grader::rightAnswer(self::mc(false, [0.5, 0.5, -1.0])));
        self::assertSame('Salah', Grader::rightAnswer(self::q('truefalse', ['answers' => [self::a('true', 0.0), self::a('false', 1.0)]])));
        self::assertSame('&lt;b&gt;', Grader::rightAnswer(self::sa([['<b>', 1.0]])));
        self::assertSame('2 m', Grader::rightAnswer(self::num([['2', 1.0, 0.0]], [['m', 1.0], ['cm', 100.0]])));
        self::assertStringContainsString('Tokyo → Jepang', Grader::rightAnswer(self::matching()));
        self::assertSame('Jakarta; 10; a, b; y', Grader::rightAnswer(self::cloze()));
    }

    public function test_matched_answer_index(): void
    {
        self::assertSame(2, Grader::matchedAnswer(self::mc(true, [1.0, 0.0, -0.5]), ['answer' => 2]));
        self::assertNull(Grader::matchedAnswer(self::mc(false, [0.5, 0.5]), ['choices' => [0]]));
        self::assertSame(1, Grader::matchedAnswer(self::sa([['*', 0.0], ['Jakarta', 1.0]]), ['answer' => 'jakarta']));
        self::assertSame(0, Grader::matchedAnswer(self::sa([['*', 0.0], ['Jakarta', 1.0]]), ['answer' => 'Bandung']));
        self::assertNull(Grader::matchedAnswer(self::sa([['Jakarta', 1.0]]), ['answer' => 'Bandung']));
        self::assertSame(1, Grader::matchedAnswer(self::num([['10', 0.5, 2.0], ['10', 1.0, 0.1]]), ['answer' => '10,05']));
        self::assertSame(1, Grader::matchedAnswer(self::q('truefalse', ['answers' => [self::a('true', 0.0), self::a('false', 1.0)]]), ['answer' => 'false']));
    }

    public function test_right_answer_file_urls_use_answer_area(): void
    {
        $q = self::mc(true, [1.0, 0.0]);
        $q['data']['answers'][0]['text'] = '<img src="@@PLUGINFILE@@/a.png">';
        self::assertSame('<img src="/f/answer:0/a.png">', Grader::rightAnswer($q, fn ($area, $name) => "/f/$area/$name"));
    }

    public function test_short_answer_matcher(): void
    {
        self::assertTrue(ShortAnswerMatcher::matches('ÉCOLE', 'école', false));
        self::assertFalse(ShortAnswerMatcher::matches('ÉCOLE', 'école', true));
        self::assertTrue(ShortAnswerMatcher::matches('a*b', 'a\*b', false));
        self::assertFalse(ShortAnswerMatcher::matches('axb', 'a\*b', false));
        self::assertTrue(ShortAnswerMatcher::matches('ibu   kota', 'ibu kota', false));
        self::assertTrue(ShortAnswerMatcher::matches('a.b', 'a.b', false));
        self::assertFalse(ShortAnswerMatcher::matches('axb', 'a.b', false));
    }

    public function test_number_parser(): void
    {
        self::assertSame(3.14, NumberParser::parse('3,14'));
        self::assertSame(3.14, NumberParser::parse('3.14'));
        self::assertSame(1234.5, NumberParser::parse('1.234,5'));
        self::assertSame(1234.5, NumberParser::parse('1,234.5'));
        self::assertSame(1000.0, NumberParser::parse('1e3'));
        self::assertSame(-2.0, NumberParser::parse(' -2 '));
        self::assertNull(NumberParser::parse('abc'));
        self::assertNull(NumberParser::parse(''));
        self::assertNull(NumberParser::parse('1,2,3x'));
    }
}
