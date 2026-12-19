<?php

namespace App\Enums;

enum TransferStatus: string
{
    case EnTransit = 'en_transit';
    case ARegler = 'a_regler';
    case Recu = 'recu';
    case Regle = 'regle';
    case Annule = 'annule';

    public function label(): string
    {
        return match ($this) {
            self::EnTransit => 'En transit',
            self::ARegler => 'À régler',
            self::Recu => 'Reçu',
            self::Regle => 'Réglé',
            self::Annule => 'Annulé',
        };
    }
}
