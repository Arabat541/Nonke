<?php

if (! function_exists('fcfa')) {
    /**
     * Formate un montant entier en FCFA : « 125 000 FCFA » (espaces insécables).
     */
    function fcfa(int $montant): string
    {
        return number_format($montant, 0, '', "\u{00A0}")."\u{00A0}FCFA";
    }
}
