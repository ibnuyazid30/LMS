<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Infra\Config;
use App\Ops\EnvGuard;
use PHPUnit\Framework\TestCase;

final class EnvGuardTest extends TestCase
{
    public function test_refuses_in_production_without_force(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('--paksa');
        EnvGuard::refuseInProduction(Config::fromArray(['APP_ENV' => 'production']), false, 'seed');
    }

    public function test_allows_with_force_or_outside_production(): void
    {
        EnvGuard::refuseInProduction(Config::fromArray(['APP_ENV' => 'production']), true, 'seed');
        EnvGuard::refuseInProduction(Config::fromArray(['APP_ENV' => 'local']), false, 'seed');
        EnvGuard::refuseInProduction(Config::fromArray([]), false, 'seed');
        $this->addToAssertionCount(1);
    }
}
