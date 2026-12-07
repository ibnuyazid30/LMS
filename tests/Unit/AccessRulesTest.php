<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Quiz\AccessRules;
use PHPUnit\Framework\TestCase;

final class AccessRulesTest extends TestCase
{
    private static function quiz(array $over = []): array
    {
        return array_merge(['time_open' => null, 'time_close' => null, 'attempts_allowed' => 0, 'ip_subnets' => '', 'password_hash' => null], $over);
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('Asia/Jakarta'));
    }

    public function test_unrestricted_quiz_is_open(): void
    {
        self::assertNull(AccessRules::check(self::quiz(), 5, '1.2.3.4', false, self::now()));
    }

    public function test_not_open_yet(): void
    {
        $msg = AccessRules::check(self::quiz(['time_open' => '2026-12-10 09:00:00+07']), 0, '1.2.3.4', false, self::now());
        self::assertStringContainsString('Kuis dibuka', (string) $msg);
        self::assertStringContainsString('09.00', (string) $msg);
    }

    public function test_closed(): void
    {
        self::assertStringContainsString('ditutup', (string) AccessRules::check(self::quiz(['time_close' => '2026-12-10 00:00:00+00']), 0, '1.2.3.4', false, self::now()));
        self::assertNull(AccessRules::check(self::quiz(['time_open' => '2026-12-10 07:00:00+07', 'time_close' => '2026-12-10 09:00:00+07']), 0, '1.2.3.4', false, self::now()));
    }

    public function test_attempts_exhausted(): void
    {
        self::assertStringContainsString('habis', (string) AccessRules::check(self::quiz(['attempts_allowed' => 2]), 2, '1.2.3.4', false, self::now()));
        self::assertNull(AccessRules::check(self::quiz(['attempts_allowed' => 2]), 1, '1.2.3.4', false, self::now()));
    }

    public function test_ip_restriction(): void
    {
        $q = self::quiz(['ip_subnets' => '192.168.1.0/24, 10.0.0.0/8']);
        self::assertNull(AccessRules::check($q, 0, '10.1.2.3', false, self::now()));
        self::assertSame('Kuis hanya bisa dikerjakan dari jaringan sekolah.', AccessRules::check($q, 0, '8.8.8.8', false, self::now()));
    }

    public function test_password_required(): void
    {
        $q = self::quiz(['password_hash' => '$argon2id$x']);
        self::assertStringContainsString('kata sandi', (string) AccessRules::check($q, 0, '1.2.3.4', false, self::now()));
        self::assertNull(AccessRules::check($q, 0, '1.2.3.4', true, self::now()));
    }
}
