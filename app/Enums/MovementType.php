<?php

namespace App\Enums;

/**
 * Motifs d'un mouvement de stock. Chaque écriture de stock en porte un.
 */
enum MovementType: string
{
    case Achat = 'achat';
    case Troc = 'troc';
    case Vente = 'vente';
    case Annulation = 'annulation';
    case TransfertSortie = 'transfert_sortie';
    case TransfertEntree = 'transfert_entree';
    case TransfertRetour = 'transfert_retour';
    case Ajustement = 'ajustement';
    case Perte = 'perte';
    case Sav = 'sav';

    public function label(): string
    {
        return match ($this) {
            self::Achat => 'Achat',
            self::Troc => 'Reprise en troc',
            self::Vente => 'Vente',
            self::Annulation => 'Annulation de vente',
            self::TransfertSortie => 'Transfert envoyé',
            self::TransfertEntree => 'Transfert reçu',
            self::TransfertRetour => 'Retour de transfert',
            self::Ajustement => 'Ajustement',
            self::Perte => 'Perte',
            self::Sav => 'SAV',
        };
    }
}
