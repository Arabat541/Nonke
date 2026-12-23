<?php

namespace App\Enums;

/** Réponse du fournisseur sur une ligne de retour. */
enum SupplierReturnOutcome: string
{
    case Avoir = 'avoir';
    case Remplacement = 'remplacement';
    case Repare = 'repare';
    case Refuse = 'refuse';

    public function label(): string
    {
        return match ($this) {
            self::Avoir => 'Avoir',
            self::Remplacement => 'Remplacement',
            self::Repare => 'Réparé',
            self::Refuse => 'Refusé',
        };
    }
}
