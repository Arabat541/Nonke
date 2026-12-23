<?php

namespace App\Enums;

/**
 * Motifs d'un mouvement de stock. Chaque écriture de stock en porte un.
 */
enum MovementType: string
{
    case Achat = 'achat';
    case Troc = 'troc';
    case TrocRendu = 'troc_rendu';
    case Vente = 'vente';
    case Annulation = 'annulation';
    case TransfertSortie = 'transfert_sortie';
    case TransfertEntree = 'transfert_entree';
    case TransfertRetour = 'transfert_retour';
    case Ajustement = 'ajustement';
    case Perte = 'perte';
    case Sav = 'sav';
    case RetourFournisseur = 'retour_fournisseur';
    case RemplacementFournisseur = 'remplacement_fournisseur';

    public function label(): string
    {
        return match ($this) {
            self::Achat => 'Achat',
            self::Troc => 'Reprise en troc',
            self::TrocRendu => 'Ancien téléphone rendu au client',
            self::Vente => 'Vente',
            self::Annulation => 'Annulation de vente',
            self::TransfertSortie => 'Transfert envoyé',
            self::TransfertEntree => 'Transfert reçu',
            self::TransfertRetour => 'Retour de transfert',
            self::Ajustement => 'Ajustement',
            self::Perte => 'Perte',
            self::Sav => 'SAV',
            self::RetourFournisseur => 'Retour fournisseur',
            self::RemplacementFournisseur => 'Remplacement fournisseur',
        };
    }
}
