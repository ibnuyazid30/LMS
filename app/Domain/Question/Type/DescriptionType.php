<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

final class DescriptionType extends AbstractType
{
    protected const DEFAULT_GRADE = 0.0;
    protected const DEFAULT_PENALTY = 0.0;

    public function qtype(): string
    {
        return 'description';
    }

    public function label(): string
    {
        return 'Deskripsi (tanpa nilai)';
    }

    protected function defaultData(): array
    {
        return [];
    }

    protected function dataFromForm(array $in): array
    {
        return [];
    }

    protected function adjust(array $q): array
    {
        $q['defaultgrade'] = 0.0;
        $q['penalty'] = 0.0;
        return $q;
    }

    protected function validateData(array $q): array
    {
        return [];
    }
}
