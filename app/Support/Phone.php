<?php

namespace App\Support;

class Phone
{
    /**
     * Ramène un numéro ivoirien à ses 10 chiffres : « +225 07 07 07 07 07 » → « 0707070707 ».
     */
    public static function normalize(string $saisie): string
    {
        $chiffres = preg_replace('/\D+/', '', $saisie);

        foreach (['00225', '225'] as $indicatif) {
            if (strlen($chiffres) > 10 && str_starts_with($chiffres, $indicatif)) {
                return substr($chiffres, strlen($indicatif));
            }
        }

        return $chiffres;
    }
}
