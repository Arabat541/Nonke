<?php

namespace App\Enums;

enum SupplierReturnStatus: string
{
    case Envoye = 'envoye';
    case Clos = 'clos';
    case Annule = 'annule';

    public function label(): string
    {
        return match ($this) {
            self::Envoye => 'Envoyé',
            self::Clos => 'Clos',
            self::Annule => 'Annulé',
        };
    }
}
