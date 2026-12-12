<?php
declare(strict_types=1);

namespace App\Domain\Question;

use App\Domain\Question\Type;

/** Registri tipe soal yang didukung. */
final class QuestionTypes
{
    private const CLASSES = [
        'multichoice' => Type\MultichoiceType::class,
        'truefalse' => Type\TruefalseType::class,
        'shortanswer' => Type\ShortanswerType::class,
        'numerical' => Type\NumericalType::class,
        'matching' => Type\MatchingType::class,
        'essay' => Type\EssayType::class,
        'description' => Type\DescriptionType::class,
        'cloze' => Type\ClozeType::class,
    ];

    public static function has(string $qtype): bool
    {
        return isset(self::CLASSES[$qtype]);
    }

    public static function get(string $qtype): Type\QuestionType
    {
        static $cache = [];
        if (!self::has($qtype)) {
            throw new \DomainException("Tipe soal '$qtype' tidak didukung.");
        }
        return $cache[$qtype] ??= new (self::CLASSES[$qtype])();
    }

    /** @return array<string,string> qtype => label */
    public static function names(): array
    {
        $out = [];
        foreach (array_keys(self::CLASSES) as $t) {
            $out[$t] = self::get($t)->label();
        }
        return $out;
    }
}
