<?php

namespace App\Enums;

/** D'où vient l'argent : la caisse de la boutique, ou l'argent du patron (aucune ligne de caisse). */
enum SupplierPaymentSource: string
{
    case Caisse = 'caisse';
    case HorsCaisse = 'hors_caisse';

    public function label(): string
    {
        return match ($this) {
            self::Caisse => 'Caisse',
            self::HorsCaisse => 'Hors caisse',
        };
    }
}
