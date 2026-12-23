<?php

namespace App\Enums;

/** D'où vient l'argent : la caisse de la boutique, la banque (virement, chèque) ou l'argent du patron. Seule la caisse a une ligne de caisse. */
enum SupplierPaymentSource: string
{
    case Caisse = 'caisse';
    case Banque = 'banque';
    case HorsCaisse = 'hors_caisse';

    public function label(): string
    {
        return match ($this) {
            self::Caisse => 'Caisse',
            self::Banque => 'Banque',
            self::HorsCaisse => 'Hors caisse',
        };
    }
}
