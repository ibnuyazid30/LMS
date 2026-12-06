<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Question\Fraction;
use PHPUnit\Framework\TestCase;

final class FractionTest extends TestCase
{
    public function test_percent_round_trip(): void
    {
        foreach (['33.33333' => 0.3333333, '-50' => -0.5, '100' => 1.0, '0' => 0.0, '83.33333' => 0.8333333, '14.28571' => 0.1428571, '12.5' => 0.125, '-100' => -1.0] as $p => $f) {
            self::assertSame($f, Fraction::fromPercent((string) $p), "dari $p");
            self::assertSame((string) $p, Fraction::toPercent($f), "ke $p");
        }
        self::assertSame(0.5, Fraction::fromPercent(' 50.0000000 '));
        self::assertSame('0', Fraction::toPercent(-0.0));
    }

    public function test_rejects_out_of_range_or_garbage(): void
    {
        foreach (['150', '-100.1', 'abc', ''] as $bad) {
            try {
                Fraction::fromPercent($bad);
                self::fail("Harus ditolak: $bad");
            } catch (\DomainException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_choices_contain_moodle_values(): void
    {
        foreach (['100', '83.33333', '33.33333', '0', '-33.33333', '-100'] as $c) {
            self::assertContains($c, Fraction::CHOICES);
        }
    }
}
