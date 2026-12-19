<?php

namespace App\Enums;

enum CashMovementType: string
{
    case Vente = 'vente';
    case Remboursement = 'remboursement';
    case ComplementSav = 'complement_sav';
    case Fournisseur = 'fournisseur';
    case Depense = 'depense';
    case ReparationSav = 'reparation_sav';
    case VersCoffre = 'vers_coffre';
    case DepuisTiroir = 'depuis_tiroir';
    case VersTiroir = 'vers_tiroir';
    case DepuisCoffre = 'depuis_coffre';
    case EcartCloture = 'ecart_cloture';
    case Collecte = 'collecte';
    case EcartCollecte = 'ecart_collecte';
    case Ajustement = 'ajustement';

    public function label(): string
    {
        return match ($this) {
            self::Vente => 'Vente',
            self::Remboursement => 'Remboursement',
            self::ComplementSav => 'Complément SAV',
            self::Fournisseur => 'Paiement fournisseur',
            self::Depense => 'Dépense',
            self::ReparationSav => 'Réparation SAV',
            self::VersCoffre => 'Vers le coffre',
            self::DepuisTiroir => 'Depuis le tiroir',
            self::VersTiroir => 'Vers le tiroir',
            self::DepuisCoffre => 'Depuis le coffre',
            self::EcartCloture => 'Écart de clôture',
            self::Collecte => 'Collecte',
            self::EcartCollecte => 'Écart de collecte',
            self::Ajustement => 'Ajustement',
        };
    }

    /** Lignes qui rendent un solde exact quel qu'en soit le signe : la règle du solde ne s'y applique pas. */
    public function bypassesBalance(): bool
    {
        return in_array($this, [self::EcartCloture, self::EcartCollecte, self::Ajustement], true);
    }
}
