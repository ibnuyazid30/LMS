<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Quiz\ResponseNormalizer;
use PHPUnit\Framework\TestCase;

final class ResponseNormalizerTest extends TestCase
{
    private const MC1 = ['qtype' => 'multichoice', 'single' => true, 'order' => [2, 0, 1]];
    private const MCN = ['qtype' => 'multichoice', 'single' => false, 'order' => [0, 1, 2, 3]];

    public function test_multichoice_single(): void
    {
        self::assertSame(['answer' => 2], ResponseNormalizer::normalize('multichoice', ['answer' => '2'], self::MC1));
        self::assertSame([], ResponseNormalizer::normalize('multichoice', ['answer' => '5'], self::MC1));
        self::assertSame([], ResponseNormalizer::normalize('multichoice', ['answer' => 'x'], self::MC1));
        self::assertSame([], ResponseNormalizer::normalize('multichoice', ['answer' => ''], self::MC1));
    }

    public function test_multichoice_multi_unique_sorted(): void
    {
        self::assertSame(['choices' => [0, 3]], ResponseNormalizer::normalize('multichoice', ['choices' => ['3', '0', '3', '9', 'a']], self::MCN));
        self::assertSame([], ResponseNormalizer::normalize('multichoice', ['choices' => []], self::MCN));
        self::assertSame([], ResponseNormalizer::normalize('multichoice', ['choices' => 'x'], self::MCN));
    }

    public function test_truefalse_and_text(): void
    {
        self::assertSame(['answer' => 'false'], ResponseNormalizer::normalize('truefalse', ['answer' => 'false'], ['qtype' => 'truefalse']));
        self::assertSame([], ResponseNormalizer::normalize('truefalse', ['answer' => 'maybe'], ['qtype' => 'truefalse']));
        self::assertSame(['answer' => 'Jakarta'], ResponseNormalizer::normalize('shortanswer', ['answer' => '  Jakarta '], ['qtype' => 'shortanswer']));
        self::assertSame(255, mb_strlen(ResponseNormalizer::normalize('shortanswer', ['answer' => str_repeat('é', 300)], ['qtype' => 'shortanswer'])['answer']));
        self::assertSame(['answer' => '3,5', 'unit' => 'cm'], ResponseNormalizer::normalize('numerical', ['answer' => '3,5', 'unit' => 'cm'], ['qtype' => 'numerical']));
        self::assertSame([], ResponseNormalizer::normalize('numerical', ['answer' => '', 'unit' => 'cm'], ['qtype' => 'numerical']));
    }

    public function test_essay_truncated(): void
    {
        $r = ResponseNormalizer::normalize('essay', ['answer' => str_repeat('é', 60000)], ['qtype' => 'essay']);
        self::assertLessThanOrEqual(100000, strlen($r['answer']));
        self::assertTrue(mb_check_encoding($r['answer'], 'UTF-8'));
        self::assertSame([], ResponseNormalizer::normalize('essay', ['answer' => '   '], ['qtype' => 'essay']));
    }

    public function test_non_array_input_is_empty(): void
    {
        self::assertSame([], ResponseNormalizer::normalize('shortanswer', 'teks', ['qtype' => 'shortanswer']));
        self::assertSame([], ResponseNormalizer::normalize('shortanswer', ['answer' => ['x']], ['qtype' => 'shortanswer']));
        self::assertSame([], ResponseNormalizer::normalize('description', ['answer' => 'x'], ['qtype' => 'description']));
    }

    public function test_matching_filters_unknown_stems_and_choices(): void
    {
        $slot = ['qtype' => 'matching', 'stems' => [0, 1, 2], 'choices' => [2, 0, 1, 3]];
        self::assertSame(['sub' => [0 => 1, 2 => 3]], ResponseNormalizer::normalize('matching', ['sub' => ['0' => '1', '2' => '3', '7' => '0', '1' => '9']], $slot));
        self::assertSame([], ResponseNormalizer::normalize('matching', ['sub' => ['0' => '']], $slot));
    }

    public function test_cloze_drops_unknown_subs(): void
    {
        $slot = ['qtype' => 'cloze', 'subs' => [1 => ['type' => 'shortanswer', 'count' => 1], 2 => ['type' => 'multichoice', 'count' => 3], 3 => ['type' => 'multiresponse', 'count' => 3]]];
        self::assertSame(
            ['sub' => [1 => 'Jakarta', 2 => 1, 3 => [0, 2]]],
            ResponseNormalizer::normalize('cloze', ['sub' => ['1' => ' Jakarta ', '2' => '1', '3' => ['2', '0', '5'], '9' => 'x']], $slot)
        );
        self::assertSame([], ResponseNormalizer::normalize('cloze', ['sub' => ['2' => '7']], $slot));
    }
}
