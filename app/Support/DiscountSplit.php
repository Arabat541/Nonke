<?php

namespace App\Support;

/** Répartition d'une remise sur les lignes d'une vente, au prorata de leur total. */
class DiscountSplit
{
    /**
     * Part de chaque ligne = remise × total de la ligne ÷ somme, arrondie à l'entier inférieur ; le reste
     * des arrondis va à la ligne au plus gros total (la première en cas d'égalité). La somme des parts
     * égale toujours la remise.
     *
     * @param  array<int|string, int>  $lineTotals
     * @return array<int|string, int>
     */
    public static function split(array $lineTotals, int $discount): array
    {
        $sum = array_sum($lineTotals);
        if ($discount <= 0 || $sum <= 0) {
            return array_map(fn () => 0, $lineTotals);
        }

        $shares = array_map(fn (int $total) => intdiv($total * $discount, $sum), $lineTotals);

        $biggest = array_key_first($lineTotals);
        foreach ($lineTotals as $key => $total) {
            if ($total > $lineTotals[$biggest]) {
                $biggest = $key;
            }
        }
        $shares[$biggest] += $discount - array_sum($shares);

        return $shares;
    }
}
