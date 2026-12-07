<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\LoadTest\AnswerKey;
use PHPUnit\Framework\TestCase;

final class AnswerKeyTest extends TestCase
{
    public function test_number_from_username(): void
    {
        self::assertSame(42, AnswerKey::number('siswa0042'));
        self::assertSame(1700, AnswerKey::number('siswa1700'));
        self::assertSame(0, AnswerKey::number('guru'));
    }

    public function test_final_answers_per_type(): void
    {
        // k = 42 + 7 = 49
        self::assertSame(['answer' => '1'], AnswerKey::final('siswa0042', ['slot' => 7, 'qtype' => 'multichoice', 'order' => [3, 0, 2, 1]]));
        self::assertSame(['answer' => 'true'], AnswerKey::final('siswa0042', ['slot' => 7, 'qtype' => 'truefalse']));
        self::assertSame(['answer' => '49'], AnswerKey::final('siswa0042', ['slot' => 7, 'qtype' => 'shortanswer']));
        self::assertSame(['answer' => '49'], AnswerKey::final('siswa0042', ['slot' => 7, 'qtype' => 'numerical']));
        self::assertSame(['answer' => 'Esai 49'], AnswerKey::final('siswa0042', ['slot' => 7, 'qtype' => 'essay']));
        self::assertNull(AnswerKey::final('siswa0042', ['slot' => 7, 'qtype' => 'description']));
    }

    public function test_draft_differs_from_final(): void
    {
        foreach (['multichoice', 'truefalse', 'shortanswer', 'numerical', 'essay'] as $t) {
            $slot = ['slot' => 3, 'qtype' => $t, 'order' => [0, 1, 2, 3]];
            self::assertNotSame(AnswerKey::final('siswa0010', $slot), AnswerKey::draft('siswa0010', $slot), $t);
        }
        self::assertSame(['answer' => '2'], AnswerKey::draft('siswa0010', ['slot' => 3, 'qtype' => 'multichoice', 'order' => [0, 1, 2, 3]]));
    }
}
