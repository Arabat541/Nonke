<?php

namespace App\Enums;

enum SaleStatus: string
{
    case EnAttente = 'en_attente';
    case Refusee = 'refusee';
    case AEncaisser = 'a_encaisser';
    case Payee = 'payee';
    case Abandonnee = 'abandonnee';
    case Annulee = 'annulee';

    public function label(): string
    {
        return match ($this) {
            self::EnAttente => 'En attente de validation',
            self::Refusee => 'Remise refusée',
            self::AEncaisser => 'À encaisser',
            self::Payee => 'Payée',
            self::Abandonnee => 'Abandonnée',
            self::Annulee => 'Annulée',
        };
    }

    /** Vente ni encaissée ni close : ses articles sont encore réservés. */
    public function isOpen(): bool
    {
        return in_array($this, [self::EnAttente, self::Refusee, self::AEncaisser], true);
    }
}
