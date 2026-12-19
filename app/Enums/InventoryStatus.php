<?php

namespace App\Enums;

enum InventoryStatus: string
{
    case Ouvert = 'ouvert';
    case Valide = 'valide';
    case Annule = 'annule';

    public function label(): string
    {
        return match ($this) {
            self::Ouvert => 'En cours',
            self::Valide => 'Validé',
            self::Annule => 'Annulé',
        };
    }
}
