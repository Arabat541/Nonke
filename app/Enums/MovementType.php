<?php

namespace App\Enums;

/**
 * Motifs d'un mouvement de stock. L'étape 2 n'écrit que « achat » ; les autres servent aux étapes suivantes.
 */
enum MovementType: string
{
    case Achat = 'achat';
    case Troc = 'troc';
    case Vente = 'vente';
    case Annulation = 'annulation';
    case TransfertSortie = 'transfert_sortie';
    case TransfertEntree = 'transfert_entree';
    case Ajustement = 'ajustement';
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
            self::Ajustement => 'Ajustement d\'inventaire',
            self::Sav => 'SAV',
        };
    }
}
