<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

enum ExpenseRhythm: string
{
    case Hebdomadaire = 'hebdomadaire';
    case Mensuel = 'mensuel';

    public function label(): string
    {
        return match ($this) {
            self::Hebdomadaire => 'Chaque semaine',
            self::Mensuel => 'Chaque mois',
        };
    }

    /** Échéance suivante ; fin de mois : le 31 janvier donne le 28 (ou 29) février. */
    public function next(CarbonImmutable $date): CarbonImmutable
    {
        return match ($this) {
            self::Hebdomadaire => $date->addWeek(),
            self::Mensuel => $date->addMonthNoOverflow(),
        };
    }
}
