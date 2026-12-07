<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

/** Pencocokan jawaban singkat ala Moodle: `*` wildcard, `\*` bintang literal, spasi dirapikan. */
final class ShortAnswerMatcher
{
    public static function matches(string $response, string $pattern, bool $usecase): bool
    {
        $response = self::tidy($response);
        $pattern = self::tidy($pattern);
        $regex = '';
        foreach (preg_split('/(\\\\\*|\*)/u', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
            $regex .= match ($part) {
                '*' => '.*',
                '\*' => '\*',
                default => preg_quote($part, '/'),
            };
        }
        return preg_match('/^' . $regex . '$/su' . ($usecase ? '' : 'i'), $response) === 1;
    }

    private static function tidy(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }
}
