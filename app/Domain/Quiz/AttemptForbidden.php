<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

/** Attempt tidak ada atau bukan milik pengguna ini (sengaja tidak dibedakan). */
final class AttemptForbidden extends \RuntimeException
{
}
