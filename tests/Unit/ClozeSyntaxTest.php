<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Question\ClozeSyntax;
use PHPUnit\Framework\TestCase;

final class ClozeSyntaxTest extends TestCase
{
    public function test_parses_shortanswer_with_weight_feedback_and_partial_credit(): void
    {
        $r = ClozeSyntax::parse('<p>Ibu kota: {2:SHORTANSWER:=Jakarta#Benar~%50%Batavia#Nama lama~*#Salah}.</p>');
        self::assertSame('<p>Ibu kota: {#1}.</p>', $r['text']);
        self::assertSame([[
            'type' => 'shortanswer', 'weight' => 2, 'usecase' => false, 'layout' => 0, 'shuffle' => false,
            'answers' => [
                ['text' => 'Jakarta', 'fraction' => 1.0, 'feedback' => 'Benar'],
                ['text' => 'Batavia', 'fraction' => 0.5, 'feedback' => 'Nama lama'],
                ['text' => '*', 'fraction' => 0.0, 'feedback' => 'Salah'],
            ],
        ]], $r['subquestions']);
    }

    /** @return array<string,array{0:string,1:string,2:int,3:bool,4:bool}> kode → tipe, layout, shuffle, usecase */
    public static function codes(): array
    {
        return [
            'SHORTANSWER' => ['SHORTANSWER', 'shortanswer', 0, false, false], 'SA' => ['SA', 'shortanswer', 0, false, false],
            'MW' => ['MW', 'shortanswer', 0, false, false], 'SHORTANSWER_C' => ['SHORTANSWER_C', 'shortanswer', 0, false, true],
            'SAC' => ['SAC', 'shortanswer', 0, false, true], 'MWC' => ['MWC', 'shortanswer', 0, false, true],
            'NUMERICAL' => ['NUMERICAL', 'numerical', 0, false, false], 'NM' => ['NM', 'numerical', 0, false, false],
            'MULTICHOICE' => ['MULTICHOICE', 'multichoice', 0, false, false], 'MC' => ['MC', 'multichoice', 0, false, false],
            'MULTICHOICE_V' => ['MULTICHOICE_V', 'multichoice', 1, false, false], 'MCV' => ['MCV', 'multichoice', 1, false, false],
            'MULTICHOICE_H' => ['MULTICHOICE_H', 'multichoice', 2, false, false], 'MCH' => ['MCH', 'multichoice', 2, false, false],
            'MULTICHOICE_S' => ['MULTICHOICE_S', 'multichoice', 0, true, false], 'MCS' => ['MCS', 'multichoice', 0, true, false],
            'MULTICHOICE_VS' => ['MULTICHOICE_VS', 'multichoice', 1, true, false], 'MCVS' => ['MCVS', 'multichoice', 1, true, false],
            'MULTICHOICE_HS' => ['MULTICHOICE_HS', 'multichoice', 2, true, false], 'MCHS' => ['MCHS', 'multichoice', 2, true, false],
            'MULTIRESPONSE' => ['MULTIRESPONSE', 'multiresponse', 1, false, false], 'MR' => ['MR', 'multiresponse', 1, false, false],
            'MULTIRESPONSE_H' => ['MULTIRESPONSE_H', 'multiresponse', 2, false, false], 'MRH' => ['MRH', 'multiresponse', 2, false, false],
            'MULTIRESPONSE_S' => ['MULTIRESPONSE_S', 'multiresponse', 1, true, false], 'MRS' => ['MRS', 'multiresponse', 1, true, false],
            'MULTIRESPONSE_HS' => ['MULTIRESPONSE_HS', 'multiresponse', 2, true, false], 'MRHS' => ['MRHS', 'multiresponse', 2, true, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codes')]
    public function test_all_type_codes(string $code, string $type, int $layout, bool $shuffle, bool $usecase): void
    {
        $sq = ClozeSyntax::parse("{:$code:=1~2}")['subquestions'][0];
        self::assertSame([$type, 1, $layout, $shuffle, $usecase], [$sq['type'], $sq['weight'], $sq['layout'], $sq['shuffle'], $sq['usecase']]);
    }

    public function test_numerical_with_tolerance_and_negative_fraction(): void
    {
        $sq = ClozeSyntax::parse('{1:NUMERICAL:=3.14:0.01#Tepat~%50%3.1:0.1~%-33.33333%0}')['subquestions'][0];
        self::assertSame([
            ['text' => '3.14', 'fraction' => 1.0, 'feedback' => 'Tepat', 'tolerance' => 0.01],
            ['text' => '3.1', 'fraction' => 0.5, 'feedback' => '', 'tolerance' => 0.1],
            ['text' => '0', 'fraction' => -0.3333333, 'feedback' => '', 'tolerance' => 0.0],
        ], $sq['answers']);
    }

    public function test_escapes_in_answers(): void
    {
        $sq = ClozeSyntax::parse('{1:MC:=a\~b \} c\#d#umpan \#balik~x\/y~\\\\z}')['subquestions'][0];
        self::assertSame(['a~b } c#d', 'x/y', '\\z'], array_column($sq['answers'], 'text'));
        self::assertSame('umpan #balik', $sq['answers'][0]['feedback']);
    }

    public function test_plain_braces_and_latex_untouched(): void
    {
        $t = '<p>$$\frac{1}{2}$$ {bukan cloze} {1:XYZ:=a} {1:SA:=ok} a{b}c</p>';
        $r = ClozeSyntax::parse($t);
        self::assertSame('<p>$$\frac{1}{2}$$ {bukan cloze} {1:XYZ:=a} {#1} a{b}c</p>', $r['text']);
        self::assertCount(1, $r['subquestions']);
        self::assertSame(['text' => 'tanpa subsoal', 'subquestions' => []], ClozeSyntax::parse('tanpa subsoal'));
    }

    public function test_build_round_trip_for_canonical_text(): void
    {
        $canonical = '<p>A {1:SHORTANSWER:=Jakarta#Benar~%50%Batavia~*#Salah} B {2:SHORTANSWER_C:=Ok}'
            . ' C {1:NUMERICAL:=3.14:0.01#Tepat~%50%3} D {1:MULTICHOICE_VS:=a\~b~c\}d\#e#fb~x}'
            . ' E {3:MULTIRESPONSE_H:%50%a~%50%b~%-100%c} F {1:MULTICHOICE:=\\\\x}</p>';
        $r = ClozeSyntax::parse($canonical);
        self::assertCount(6, $r['subquestions']);
        self::assertSame($canonical, ClozeSyntax::build($r['text'], $r['subquestions']));
        $loose = '{:SA:Jakarta~=Bandung} {:MCS:x\/y~=z}';
        $once = ClozeSyntax::parse($loose);
        $twice = ClozeSyntax::parse(ClozeSyntax::build($once['text'], $once['subquestions']));
        self::assertSame($once, $twice);
    }
}
