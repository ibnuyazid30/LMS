<?php
declare(strict_types=1);

namespace App\Domain\User;

enum AuthResult
{
    case Ok;
    case Invalid;
    case Throttled;
    case Inactive;
}
