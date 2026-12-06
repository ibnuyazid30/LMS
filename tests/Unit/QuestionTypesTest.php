<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Question\QuestionTypes;
use PHPUnit\Framework\TestCase;

final class QuestionTypesTest extends TestCase
{
    private function base(array $extra): array
    {
        return $extra + ['name' => 'Soal uji', 'questiontext' => 'Berapa 1+1?', 'generalfeedback' => '', 'defaultgrade' => '1', 'penalty' => '0.3333333'];
    }

    private function make(string $type, array $in): array
    {
        $t = QuestionTypes::get($type);
        $q = $t->fromForm($this->base($in));
        return [$q, $t->validate($q)];
    }

    public function test_names_lists_all_eight_types(): void
    {
        self::assertSame(['multichoice', 'truefalse', 'shortanswer', 'numerical', 'matching', 'essay', 'description', 'cloze'], array_keys(QuestionTypes::names()));
    }

    public function test_multichoice_single_valid_and_invalid(): void
    {
        [$q, $e] = $this->make('multichoice', ['single' => '1', 'shuffleanswers' => '1', 'answer' => [
            ['text' => '2', 'fraction' => '100', 'feedback' => 'Benar'],
            ['text' => '3', 'fraction' => '0', 'feedback' => ''],
            ['text' => '', 'fraction' => '0', 'feedback' => ''],
        ]]);
        self::assertSame([], $e);
        self::assertSame('multichoice', $q['qtype']);
        self::assertTrue($q['data']['single']);
        self::assertCount(2, $q['data']['answers'], 'baris kosong diabaikan');
        self::assertSame(1.0, $q['data']['answers'][0]['fraction']);
        self::assertSame(['text' => 'Benar', 'format' => 'html'], $q['data']['answers'][0]['feedback']);
        self::assertSame('html', $q['questiontextformat']);

        [, $e] = $this->make('multichoice', ['single' => '1', 'answer' => [['text' => 'a', 'fraction' => '50'], ['text' => 'b', 'fraction' => '0']]]);
        self::assertArrayHasKey('answers', $e);
        [, $e] = $this->make('multichoice', ['single' => '1', 'answer' => [['text' => 'a', 'fraction' => '100']]]);
        self::assertArrayHasKey('answers', $e, 'minimal dua pilihan');
    }

    public function test_multichoice_multiple_requires_positive_total_100(): void
    {
        [, $e] = $this->make('multichoice', ['single' => '0', 'answer' => [
            ['text' => 'a', 'fraction' => '33.33333'], ['text' => 'b', 'fraction' => '33.33333'], ['text' => 'c', 'fraction' => '33.33333'], ['text' => 'd', 'fraction' => '-100'],
        ]]);
        self::assertSame([], $e);
        [, $e] = $this->make('multichoice', ['single' => '0', 'answer' => [['text' => 'a', 'fraction' => '50'], ['text' => 'b', 'fraction' => '40']]]);
        self::assertArrayHasKey('answers', $e);
    }

    public function test_truefalse(): void
    {
        [$q, $e] = $this->make('truefalse', ['correct' => 'false', 'truefeedback' => 'Salah', 'falsefeedback' => 'Betul']);
        self::assertSame([], $e);
        self::assertSame([['true', 0.0, 'Salah'], ['false', 1.0, 'Betul']],
            array_map(fn ($a) => [$a['text'], $a['fraction'], $a['feedback']['text']], $q['data']['answers']));
        self::assertSame(1.0, $q['penalty'], 'penalty benar/salah selalu 1');
    }

    public function test_shortanswer(): void
    {
        [$q, $e] = $this->make('shortanswer', ['usecase' => '1', 'answer' => [['text' => 'Jakarta', 'fraction' => '100'], ['text' => '*', 'fraction' => '0', 'feedback' => 'Salah']]]);
        self::assertSame([], $e);
        self::assertTrue($q['data']['usecase']);
        [, $e] = $this->make('shortanswer', ['answer' => [['text' => 'x', 'fraction' => '50']]]);
        self::assertArrayHasKey('answers', $e);
    }

    public function test_numerical_accepts_decimal_comma_and_rejects_text(): void
    {
        [$q, $e] = $this->make('numerical', ['answer' => [['text' => '3,14', 'tolerance' => '0,01', 'fraction' => '100']], 'unit' => [['unit' => 'm', 'multiplier' => '1'], ['unit' => '', 'multiplier' => '']]]);
        self::assertSame([], $e);
        self::assertSame('3.14', $q['data']['answers'][0]['text']);
        self::assertSame(0.01, $q['data']['answers'][0]['tolerance']);
        self::assertSame([['unit' => 'm', 'multiplier' => 1.0]], $q['data']['units']);
        [, $e] = $this->make('numerical', ['answer' => [['text' => 'tiga', 'tolerance' => '0', 'fraction' => '100']]]);
        self::assertArrayHasKey('answers', $e);
        [, $e] = $this->make('numerical', ['answer' => [['text' => '*', 'tolerance' => '', 'fraction' => '100']]]);
        self::assertSame([], $e, '* = jawaban apa pun');
    }

    public function test_matching(): void
    {
        [$q, $e] = $this->make('matching', ['shuffleanswers' => '1', 'sub' => [
            ['text' => 'Indonesia', 'answer' => 'Jakarta'], ['text' => 'Jepang', 'answer' => 'Tokyo'], ['text' => '', 'answer' => 'Paris'], ['text' => '', 'answer' => ''],
        ]]);
        self::assertSame([], $e);
        self::assertCount(3, $q['data']['subquestions'], 'pengecoh dipertahankan, baris kosong dibuang');
        [, $e] = $this->make('matching', ['sub' => [['text' => 'A', 'answer' => '1'], ['text' => '', 'answer' => '2'], ['text' => '', 'answer' => '3']]]);
        self::assertArrayHasKey('subquestions', $e);
    }

    public function test_essay_and_description(): void
    {
        [$q, $e] = $this->make('essay', ['responseformat' => 'editor', 'responserequired' => '1', 'responsefieldlines' => '15', 'attachments' => '0', 'graderinfo' => 'Rubrik']);
        self::assertSame([], $e);
        self::assertSame('Rubrik', $q['data']['graderinfo']['text']);
        self::assertSame(0.0, $q['penalty']);
        [$q, $e] = $this->make('description', ['defaultgrade' => '5']);
        self::assertSame([], $e);
        self::assertSame(0.0, $q['defaultgrade']);
    }

    public function test_cloze(): void
    {
        [$q, $e] = $this->make('cloze', ['questiontext' => 'Ibu kota {1:SA:=Jakarta} dan {3:NM:=2:0}', 'defaultgrade' => '10']);
        self::assertSame([], $e);
        self::assertSame(4.0, $q['defaultgrade'], 'nilai cloze = jumlah bobot isian');
        self::assertSame('Ibu kota {#1} dan {#2}', $q['questiontext']);
        self::assertCount(2, $q['data']['subquestions']);
        [, $e] = $this->make('cloze', ['questiontext' => 'Tanpa isian']);
        self::assertArrayHasKey('questiontext', $e);
        [, $e] = $this->make('cloze', ['questiontext' => '{1:SA:Jakarta}']);
        self::assertArrayHasKey('questiontext', $e, 'tanpa jawaban benar');
    }

    public function test_common_validation(): void
    {
        [, $e] = $this->make('essay', ['name' => '', 'questiontext' => '', 'defaultgrade' => '-1']);
        self::assertArrayHasKey('name', $e);
        self::assertArrayHasKey('questiontext', $e);
        self::assertArrayHasKey('defaultgrade', $e);
        [$q] = $this->make('essay', ['questiontext' => "Baris 1\n<baris> 2"]);
        self::assertSame("Baris 1<br />\n&lt;baris&gt; 2", $q['questiontext'], 'teks polos dari form diubah ke HTML');
    }
}
