<?php

namespace App\Support;

/**
 * How a person's name is shown: the first letter of every word in capitals.
 *
 * Only first letters change, so "mcDonald" stays "McDonald" and "dela Cruz"
 * becomes "Dela Cruz". The stored name is never rewritten.
 */
final class PersonName
{
    public static function display(?string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name) ?? '');

        return preg_replace_callback(
            "/(^|[\\s\\-'’])(\\p{Ll})/u",
            fn (array $match): string => $match[1].mb_strtoupper($match[2]),
            $name,
        ) ?? $name;
    }
}
