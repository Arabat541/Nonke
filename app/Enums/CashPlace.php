<?php

namespace App\Enums;

/** Lieu où se trouve l'argent d'une boutique. */
enum CashPlace: string
{
    case Tiroir = 'tiroir';
    case Coffre = 'coffre';

    public function label(): string
    {
        return match ($this) {
            self::Tiroir => 'Tiroir',
            self::Coffre => 'Coffre',
        };
    }
}
