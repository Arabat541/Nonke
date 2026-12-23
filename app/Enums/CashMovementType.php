<?php

namespace App\Enums;

enum CashMovementType: string
{
    case Vente = 'vente';
    case Acompte = 'acompte';
    case Echeance = 'echeance';
    case Remboursement = 'remboursement';
    case ComplementSav = 'complement_sav';
    case Fournisseur = 'fournisseur';
    case RemboursementFournisseur = 'remboursement_fournisseur';
    case AnnulationFournisseur = 'annulation_fournisseur';
    case Depense = 'depense';
    case ReparationSav = 'reparation_sav';
    case Reparation = 'reparation';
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
            self::Acompte => 'Acompte de crédit',
            self::Echeance => 'Échéance de crédit',
            self::Remboursement => 'Remboursement',
            self::ComplementSav => 'Complément SAV',
            self::Fournisseur => 'Paiement fournisseur',
            self::RemboursementFournisseur => 'Avoir remboursé par un fournisseur',
            self::AnnulationFournisseur => 'Annulation paiement fournisseur',
            self::Depense => 'Dépense',
            self::ReparationSav => 'Réparation SAV',
            self::Reparation => 'Réparation',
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

    /**
     * Lignes qui rendent un solde exact quel qu'en soit le signe, et versement au coffre d'une clôture (il emporte
     * exactement le compté vérifié, même si un ajustement après le comptage a fait passer le tiroir sous 0) :
     * la règle du solde ne s'y applique pas.
     */
    public function bypassesBalance(): bool
    {
        return in_array($this, [self::EcartCloture, self::VersCoffre, self::EcartCollecte, self::Ajustement], true);
    }
}
