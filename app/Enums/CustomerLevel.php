<?php

namespace App\Enums;

enum CustomerLevel: string
{
    case Simple = 'simple';
    case Complete = 'complete';

    public function label(): string
    {
        return match ($this) {
            self::Simple => 'Fiche simple',
            self::Complete => 'Fiche complète',
        };
    }
}
