<?php

namespace App\Support;

/**
 * IMEI saisi à la main : 15 chiffres. Une clé de Luhn fausse est un avertissement, jamais un blocage.
 */
class Imei
{
    public static function normalize(string $imei): string
    {
        return preg_replace('/\D/', '', $imei) ?? '';
    }

    public static function isWellFormed(string $imei): bool
    {
        return preg_match('/^\d{15}$/', $imei) === 1;
    }

    public static function passesLuhn(string $imei): bool
    {
        if (! self::isWellFormed($imei)) {
            return false;
        }

        $sum = 0;
        foreach (str_split(strrev($imei)) as $i => $digit) {
            $d = (int) $digit;
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return $sum % 10 === 0;
    }
}
