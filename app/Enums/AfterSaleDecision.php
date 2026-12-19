<?php

namespace App\Enums;

enum AfterSaleDecision: string
{
    case Reparation = 'reparation';
    case Echange = 'echange';
    case Remboursement = 'remboursement';
    case Refus = 'refus';

    public function label(): string
    {
        return match ($this) {
            self::Reparation => 'Réparation',
            self::Echange => 'Échange',
            self::Remboursement => 'Remboursement',
            self::Refus => 'Refus',
        };
    }
}
