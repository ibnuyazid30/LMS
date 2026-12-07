<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Quiz\QuizSettings;
use PHPUnit\Framework\TestCase;

final class QuizSettingsTest extends TestCase
{
    private static function valid(array $over = []): array
    {
        return array_merge([
            'title' => 'Ulangan Bab 1', 'intro' => 'Kerjakan dengan jujur.',
            'time_open' => '2026-12-10T07:30', 'time_close' => '2026-12-10T09:00', 'time_limit_min' => '60',
            'attempts_allowed' => '2', 'grade_method' => 'average', 'shuffle_questions' => '1', 'shuffle_answers' => '1',
            'questions_per_page' => '5', 'max_grade' => '100', 'password' => '', 'ip_subnets' => '',
            'tab_policy' => 'warn', 'tab_limit' => '3',
        ], $over);
    }

    private static function tz(): \DateTimeZone
    {
        return new \DateTimeZone('Asia/Jakarta');
    }

    public function test_valid_input_produces_settings(): void
    {
        $r = QuizSettings::fromForm(self::valid(), self::tz());
        self::assertSame([], $r['errors']);
        $s = $r['settings'];
        self::assertSame('Ulangan Bab 1', $s['title']);
        self::assertSame(3600, $s['time_limit_sec']);
        self::assertSame('2026-12-10T07:30:00+07:00', $s['time_open']->format(DATE_ATOM));
        self::assertSame('2026-12-10T09:00:00+07:00', $s['time_close']->format(DATE_ATOM));
        self::assertSame(2, $s['attempts_allowed']);
        self::assertSame('average', $s['grade_method']);
        self::assertTrue($s['shuffle_questions']);
        self::assertSame(5, $s['questions_per_page']);
        self::assertSame(100.0, $s['max_grade']);
        self::assertSame('warn', $s['tab_policy']);
        self::assertNull($s['password'], 'kosong = tidak diubah');
    }

    public function test_empty_times_and_limit_mean_unlimited(): void
    {
        $s = QuizSettings::fromForm(self::valid(['time_open' => '', 'time_close' => '', 'time_limit_min' => '0']), self::tz())['settings'];
        self::assertNull($s['time_open']);
        self::assertNull($s['time_close']);
        self::assertNull($s['time_limit_sec']);
    }

    public function test_close_must_be_after_open(): void
    {
        $r = QuizSettings::fromForm(self::valid(['time_close' => '2026-12-10T07:00']), self::tz());
        self::assertArrayHasKey('time_close', $r['errors']);
    }

    public function test_title_required_and_numbers_validated(): void
    {
        $r = QuizSettings::fromForm(self::valid(['title' => ' ', 'max_grade' => '0', 'attempts_allowed' => '-1', 'tab_limit' => '0', 'grade_method' => 'x']), self::tz());
        foreach (['title', 'max_grade', 'attempts_allowed', 'tab_limit', 'grade_method'] as $k) {
            self::assertArrayHasKey($k, $r['errors'], $k);
        }
    }

    public function test_invalid_ip_subnets_rejected(): void
    {
        self::assertArrayHasKey('ip_subnets', QuizSettings::fromForm(self::valid(['ip_subnets' => '10.0.0.0/33']), self::tz())['errors']);
        self::assertArrayHasKey('ip_subnets', QuizSettings::fromForm(self::valid(['ip_subnets' => 'abc']), self::tz())['errors']);
    }

    public function test_valid_ip_subnets_normalized(): void
    {
        $r = QuizSettings::fromForm(self::valid(['ip_subnets' => "192.168.1.0/24, 10.1.2.3\n2001:db8::/32"]), self::tz());
        self::assertSame([], $r['errors']);
        self::assertSame('192.168.1.0/24, 10.1.2.3, 2001:db8::/32', $r['settings']['ip_subnets']);
    }

    public function test_password_set_and_clear(): void
    {
        self::assertSame('rahasia', QuizSettings::fromForm(self::valid(['password' => 'rahasia']), self::tz())['settings']['password']);
        self::assertSame('', QuizSettings::fromForm(self::valid(['clear_password' => '1']), self::tz())['settings']['password']);
    }

    public function test_review_defaults_when_not_sent_and_parsed_when_sent(): void
    {
        self::assertSame(QuizSettings::DEFAULT_REVIEW, QuizSettings::fromForm(self::valid(), self::tz())['settings']['review_options']);
        $r = QuizSettings::fromForm(self::valid(['review' => ['after_submit' => ['marks' => '1'], 'after_close' => ['marks' => '1', 'correct' => '1']]]), self::tz());
        self::assertSame(['responses' => false, 'marks' => true, 'correct' => false, 'feedback' => false], $r['settings']['review_options']['after_submit']);
        self::assertTrue($r['settings']['review_options']['after_close']['correct']);
    }

    public function test_to_form_round_trips(): void
    {
        $s = QuizSettings::fromForm(self::valid(), self::tz())['settings'];
        $row = ['title' => $s['title'], 'intro' => $s['intro'], 'time_open' => '2026-12-10 07:30:00+07', 'time_close' => '2026-12-10 09:00:00+07',
            'time_limit_sec' => 3600, 'attempts_allowed' => 2, 'grade_method' => 'average', 'shuffle_questions' => true, 'shuffle_answers' => true,
            'questions_per_page' => 5, 'max_grade' => '100.00000', 'ip_subnets' => '', 'tab_policy' => 'warn', 'tab_limit' => 3,
            'review_options' => QuizSettings::DEFAULT_REVIEW, 'password_hash' => null];
        $f = QuizSettings::toForm($row, self::tz());
        self::assertSame('2026-12-10T07:30', $f['time_open']);
        self::assertSame('60', $f['time_limit_min']);
        self::assertSame('100', $f['max_grade']);
    }
}
