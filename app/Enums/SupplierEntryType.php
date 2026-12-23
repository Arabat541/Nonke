<?php

namespace App\Enums;

/** Nature d'une ligne du compte fournisseur (+ la boutique doit plus, − elle doit moins). */
enum SupplierEntryType: string
{
    case Achat = 'achat';
    case Paiement = 'paiement';
    case Avoir = 'avoir';
    case ImputationAvoir = 'imputation_avoir';
    case Correction = 'correction';
    case FraisReparation = 'frais_reparation';
    case RemboursementAvoir = 'remboursement_avoir';
    case Annulation = 'annulation';

    public function label(): string
    {
        return match ($this) {
            self::Achat => 'Achat',
            self::Paiement => 'Paiement',
            self::Avoir => 'Avoir',
            self::ImputationAvoir => 'Avoir utilisé',
            self::Correction => 'Correction',
            self::FraisReparation => 'Frais de réparation',
            self::RemboursementAvoir => 'Avoir remboursé',
            self::Annulation => 'Annulation',
        };
    }
}
