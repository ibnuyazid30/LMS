<?php
declare(strict_types=1);

namespace App\Domain\Material;

/** Konversi melebihi batas waktu: dokumen kemungkinan terlalu berat, tidak perlu dicoba ulang. */
final class ConversionTimeout extends \RuntimeException
{
}
