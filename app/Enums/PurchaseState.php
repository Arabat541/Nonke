<?php

namespace App\Enums;

/** État de règlement d'une facture fournisseur, calculé à la lecture (Purchase::state). */
enum PurchaseState: string
{
    case Paye = 'paye';
    case EnRetard = 'en_retard';
    case Partiel = 'partiel';
    case APayer = 'a_payer';

    public function label(): string
    {
        return match ($this) {
            self::Paye => 'Payée',
            self::EnRetard => 'En retard',
            self::Partiel => 'Payée en partie',
            self::APayer => 'À payer',
        };
    }
}
