<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

enum CreditRhythm: string
{
    case Journalier = 'journalier';
    case Hebdomadaire = 'hebdomadaire';
    case Mensuel = 'mensuel';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** « par jour », « par semaine », « par mois ». */
    public function unit(): string
    {
        return match ($this) {
            self::Journalier => 'jour',
            self::Hebdomadaire => 'semaine',
            self::Mensuel => 'mois',
        };
    }

    /** $n-ième date après le départ ; comptée depuis le départ, le 31 ne glisse pas au 28 pour la suite. */
    public function after(CarbonImmutable $start, int $n): CarbonImmutable
    {
        return match ($this) {
            self::Journalier => $start->addDays($n),
            self::Hebdomadaire => $start->addWeeks($n),
            self::Mensuel => $start->addMonthsNoOverflow($n),
        };
    }
}
