<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

interface QuestionType
{
    public function qtype(): string;

    public function label(): string;

    /** Soal kanonik kosong dengan nilai default tipe ini. */
    public function defaults(): array;

    /** Ubah input form menjadi soal kanonik (tanpa files). Input tidak valid ditandai NAN/kosong untuk validate(). */
    public function fromForm(array $in): array;

    /** @return array<string,string> field => pesan kesalahan */
    public function validate(array $q): array;
}
