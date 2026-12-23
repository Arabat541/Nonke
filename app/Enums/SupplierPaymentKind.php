<?php

namespace App\Enums;

enum SupplierPaymentKind: string
{
    case Paiement = 'paiement';
    case Annulation = 'annulation';
    case RemboursementAvoir = 'remboursement_avoir';

    public function label(): string
    {
        return match ($this) {
            self::Paiement => 'Paiement',
            self::Annulation => 'Annulation',
            self::RemboursementAvoir => 'Avoir remboursé',
        };
    }
}
