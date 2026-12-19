<?php

namespace App\Support;

/** Répartition d'une remise sur les lignes d'une vente, au prorata de leur total. */
class DiscountSplit
{
    /**
     * Méthode du plus fort reste : part de chaque ligne = remise × total de la ligne ÷ somme, arrondie à l'entier
     * inférieur ; les francs restants vont un par un aux lignes au plus gros reste (la première en cas d'égalité),
     * sans jamais dépasser le total de la ligne. La somme des parts égale la remise.
     *
     * @param  array<int|string, int>  $lineTotals
     * @return array<int|string, int>
     */
    public static function split(array $lineTotals, int $discount): array
    {
        $sum = array_sum($lineTotals);
        if ($discount > $sum) {
            throw new \InvalidArgumentException('La remise dépasse la somme des lignes.');
        }
        if ($discount <= 0 || $sum <= 0) {
            return array_map(fn () => 0, $lineTotals);
        }

        $shares = [];
        $remainders = [];
        foreach ($lineTotals as $key => $total) {
            $shares[$key] = intdiv($total * $discount, $sum);
            $remainders[$key] = ($total * $discount) % $sum;
        }

        // Tri stable (PHP 8) : à reste égal, l'ordre des lignes est conservé.
        arsort($remainders);
        $left = $discount - array_sum($shares);
        foreach (array_keys($remainders) as $key) {
            if ($left <= 0) {
                break;
            }
            if ($shares[$key] < $lineTotals[$key]) {
                $shares[$key]++;
                $left--;
            }
        }

        return $shares;
    }
}
