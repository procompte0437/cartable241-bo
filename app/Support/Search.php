<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Recherche du back-office : sans accents ni majuscules, débuts de mots dans n'importe quel ordre, numéros avec ou sans espaces. */
final class Search
{
    /**
     * @param  array<string|null>  $texts
     * @param  array<string|null>  $phones
     */
    public static function matches(string $query, array $texts, array $phones = []): bool
    {
        $text = ' '.self::fold(implode(' ', $texts));
        $found = true;
        foreach (array_filter(explode(' ', self::fold($query)), fn (string $w) => $w !== '') as $word) {
            $found = $found && str_contains($text, ' '.$word);
        }
        if ($found || ! preg_match('/^[\d\s+().-]*\d[\d\s+().-]*$/', $query)) {
            return $found;
        }
        $digits = self::digits($query);

        return $digits !== '' && array_filter($phones, fn (?string $p) => str_contains(self::digits((string) $p), $digits)) !== [];
    }

    private static function fold(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }

    /** « +241 060 00 00 77 », « 24160000077 » et « 060000077 » désignent le même numéro. */
    private static function digits(string $phone): string
    {
        $digits = preg_replace('/^00/', '', preg_replace('/\D+/', '', $phone));
        if (strlen($digits) >= 11 && str_starts_with($digits, '241')) {
            $digits = substr($digits, 3);
        }

        return strlen($digits) >= 8 ? ltrim($digits, '0') : $digits;
    }
}
