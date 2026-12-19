<?php

namespace App\Enums;

enum AfterSaleStatus: string
{
    case Ouvert = 'ouvert';
    case EnReparation = 'en_reparation';
    case Refuse = 'refuse';
    case Termine = 'termine';

    public function label(): string
    {
        return match ($this) {
            self::Ouvert => 'À décider',
            self::EnReparation => 'En réparation',
            self::Refuse => 'Refusé',
            self::Termine => 'Terminé',
        };
    }

    /** SAV en cours : bloque un second SAV sur le même appareil. */
    public function isActive(): bool
    {
        return in_array($this, [self::Ouvert, self::EnReparation], true);
    }
}
