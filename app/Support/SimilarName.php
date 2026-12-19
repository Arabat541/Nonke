<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Repère un nom de catalogue trop proche d'un nom existant (doublon probable, faute de frappe).
 * Des chiffres différents désignent deux modèles différents (A15 / A16) : ce n'est pas un doublon.
 */
class SimilarName
{
    /**
     * @param  iterable<string>  $existing
     */
    public static function find(string $name, iterable $existing): ?string
    {
        $needle = self::key($name);
        if ($needle === '') {
            return null;
        }

        foreach ($existing as $candidate) {
            $key = self::key($candidate);
            if ($key === $needle) {
                return $candidate;
            }

            if (self::digits($key) !== self::digits($needle)) {
                continue;
            }

            if (levenshtein(self::letters($key), self::letters($needle)) <= 2) {
                return $candidate;
            }
        }

        return null;
    }

    private static function digits(string $key): string
    {
        return preg_replace('/\D/', '', $key) ?? '';
    }

    private static function letters(string $key): string
    {
        return preg_replace('/\d/', '', $key) ?? '';
    }

    private static function key(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower(Str::ascii($value))) ?? '';
    }
}
