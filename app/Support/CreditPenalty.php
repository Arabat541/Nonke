<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Pénalité de retard d'une échéance, calculée à la lecture. Passé le délai de grâce, les périodes se comptent depuis
 * l'échéance ; chaque période commencée ajoute sa pénalité, sur le montant encore impayé quand elle s'ajoute.
 */
class CreditPenalty
{
    /**
     * Total des pénalités ajoutées à ce jour, payées ou non.
     *
     * @param  iterable<array{on: string, principal: int}>  $parts  montants payés sur l'échéance, par date (Y-m-d)
     * @param  array{type: string, value: int, rhythm: string, grace: int, cap: ?int}  $terms
     */
    public static function accrued(int $amount, CarbonImmutable $dueOn, iterable $parts, array $terms, CarbonImmutable $today): int
    {
        $today = $today->startOfDay();
        $afterGrace = $dueOn->addDays($terms['grace'] + 1);
        if ($today < $afterGrace) {
            return 0;
        }

        $total = 0;
        for ($n = 0; ; $n++) {
            $start = match ($terms['rhythm']) {
                'jour' => $dueOn->addDays($n),
                'semaine' => $dueOn->addWeeks($n),
                default => $dueOn->addMonthsNoOverflow($n),
            };
            $added = $start->addDay()->max($afterGrace);
            if ($added > $today) {
                break;
            }

            // Un paiement du jour même vient après la pénalité du jour.
            $day = $added->toDateString();
            $unpaid = $amount;
            foreach ($parts as $part) {
                $unpaid -= $part['on'] < $day ? $part['principal'] : 0;
            }
            if ($unpaid <= 0) {
                break;
            }

            $total += $terms['type'] === 'pourcentage' ? intdiv($unpaid * $terms['value'], 100) : $terms['value'];
        }

        return $terms['cap'] === null ? $total : min($total, $terms['cap']);
    }
}
