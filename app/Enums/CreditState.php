<?php

namespace App\Enums;

/** État d'un crédit. « En retard » et « en défaut » se calculent à la lecture (CreditPlan). */
enum CreditState: string
{
    case EnPreparation = 'en_preparation';
    case EnCours = 'en_cours';
    case Solde = 'solde';
    case Retracte = 'retracte';
    case Annule = 'annule';
    case Rembourse = 'rembourse';
    case Abandonne = 'abandonne';

    public function label(): string
    {
        return match ($this) {
            self::EnPreparation => 'En préparation',
            self::EnCours => 'En cours',
            self::Solde => 'Soldé',
            self::Retracte => 'Rétracté',
            self::Annule => 'Annulé',
            self::Rembourse => 'Remboursé',
            self::Abandonne => 'Abandonné',
        };
    }
}
