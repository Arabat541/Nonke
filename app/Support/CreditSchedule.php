<?php

namespace App\Support;

use App\Enums\CreditRhythm;
use Carbon\CarbonImmutable;

/** Échéancier d'un crédit : dates possibles, minimum par échéance, montants. Calcul pur, sans base. */
class CreditSchedule
{
    /**
     * Dates possibles, de la première après le délai de rétractation à la durée maximale (incluse).
     *
     * @return list<CarbonImmutable>
     */
    public static function dates(CarbonImmutable $start, CreditRhythm $rhythm, int $months, int $withdrawalDays): array
    {
        $start = $start->startOfDay();
        $first = $start->addDays($withdrawalDays);
        $last = $start->addMonthsNoOverflow($months);

        $dates = [];
        for ($n = 1; ($date = $rhythm->after($start, $n)) <= $last; $n++) {
            if ($date > $first) {
                $dates[] = $date;
            }
        }

        return $dates;
    }

    /** Solde ÷ dates possibles, au franc supérieur. */
    public static function minimum(int $balance, int $dates): int
    {
        return intdiv($balance + $dates - 1, $dates);
    }

    /**
     * Échéances de $amount, la dernière prend le reste : jamais d'échéance à 0. $amount ≥ minimum() garantit assez de dates.
     *
     * @param  list<CarbonImmutable>  $dates
     * @return list<array{due_on: CarbonImmutable, amount: int}>
     */
    public static function build(int $balance, int $amount, array $dates): array
    {
        $lines = [];
        foreach ($dates as $date) {
            if ($balance <= 0) {
                break;
            }
            $lines[] = ['due_on' => $date, 'amount' => min($amount, $balance)];
            $balance -= $amount;
        }

        return $lines;
    }
}
