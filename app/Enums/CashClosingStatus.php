<?php

namespace App\Enums;

enum CashClosingStatus: string
{
    case Comptee = 'comptee';
    case ARecompter = 'a_recompter';
    case Verifiee = 'verifiee';
    case Cloturee = 'cloturee';

    public function label(): string
    {
        return match ($this) {
            self::Comptee => 'Comptée, à vérifier',
            self::ARecompter => 'À recompter',
            self::Verifiee => 'Vérifiée, à clôturer',
            self::Cloturee => 'Clôturée',
        };
    }

    /** Clôture pas encore terminée. */
    public function isOpen(): bool
    {
        return $this !== self::Cloturee;
    }

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Comptee, self::ARecompter, self::Verifiee];
    }
}
