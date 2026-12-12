<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\User\UserValidator;
use PHPUnit\Framework\TestCase;

final class UserValidatorTest extends TestCase
{
    private function valid(array $override = []): array
    {
        return array_merge(['username' => 'siswa.01', 'name' => 'Siti', 'email' => 's@sekolah.sch.id', 'password' => 'rahasia123', 'role' => 'student'], $override);
    }

    public function test_valid_input_has_no_errors(): void
    {
        self::assertSame([], UserValidator::validate($this->valid(), true));
    }

    public function test_username_rules(): void
    {
        self::assertArrayHasKey('username', UserValidator::validate($this->valid(['username' => 'ab']), true));
        self::assertArrayHasKey('username', UserValidator::validate($this->valid(['username' => 'ada spasi']), true));
        self::assertArrayHasKey('username', UserValidator::validate($this->valid(['username' => str_repeat('a', 51)]), true));
        self::assertSame([], UserValidator::validate($this->valid(['username' => 'Budi_Santoso-2']), true), 'huruf besar dinormalisasi');
    }

    public function test_email_optional_but_must_be_valid(): void
    {
        self::assertSame([], UserValidator::validate($this->valid(['email' => '']), true));
        self::assertArrayHasKey('email', UserValidator::validate($this->valid(['email' => 'bukan-email']), true));
    }

    public function test_password_required_only_when_creating(): void
    {
        self::assertArrayHasKey('password', UserValidator::validate($this->valid(['password' => '']), true));
        self::assertSame([], UserValidator::validate($this->valid(['password' => '']), false));
        self::assertArrayHasKey('password', UserValidator::validate($this->valid(['password' => 'pendek']), false));
    }

    public function test_role_and_name_required(): void
    {
        $e = UserValidator::validate($this->valid(['role' => 'kepsek', 'name' => ' ']), true);
        self::assertArrayHasKey('role', $e);
        self::assertArrayHasKey('name', $e);
    }
}
