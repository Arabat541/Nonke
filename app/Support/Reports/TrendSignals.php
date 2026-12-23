<?php

namespace App\Support\Reports;

/**
 * Phrases « À surveiller ». Elles constatent un chiffre, jamais une cause. Calcul pur : tout vient de $m.
 */
class TrendSignals
{
    /** Ventes minimum dans la période comparée : en dessous, une variation ne veut rien dire. */
    public const MIN_SALES = 10;

    /**
     * @param  array{sales: int, salesBefore: int, soldBefore: int, profit: int, profitBefore: int, expenses: int, expensesBefore: int, debt: int, overdue: int,
     *     stockValue: int, stockValueBefore: int, dormantValue: int, sellableValue: int, dormantDays: int, shortages: list<array{model: string, sold: int, stock: int}>,
     *     shops: list<array{shop: string, profit: int, profitBefore: int, soldBefore: int}>}  $m
     * @return list<array{text: string, report: string}> `report` : rapport où lire le détail
     */
    public static function for(array $m): array
    {
        $signals = [];
        $add = function (string $text, string $report) use (&$signals) {
            $signals[] = compact('text', 'report');
        };
        $enough = $m['soldBefore'] >= self::MIN_SALES;
        $sales = self::change($m['sales'], $m['salesBefore']);

        if ($enough && $sales !== null && $sales <= -10) {
            $add('Les ventes baissent de '.self::pct($sales).' : '.fcfa($m['sales']).' contre '.fcfa($m['salesBefore']).'.', 'boutiques');
        }

        if ($enough && $m['sales'] > 0 && $m['salesBefore'] > 0) {
            [$now, $before] = [$m['profit'] / $m['sales'] * 100, $m['profitBefore'] / $m['salesBefore'] * 100];
            if (round($now - $before, 6) <= -3) {
                $add('La marge baisse : '.Section::format($now, 'percent').' des ventes contre '.Section::format($before, 'percent').'.', 'benefice');
            }
        }

        $expenses = self::change($m['expenses'], $m['expensesBefore']);
        if ($expenses !== null && $expenses >= 10 && $m['expenses'] - $m['expensesBefore'] > $m['profit'] - $m['profitBefore']) {
            $add('Les dépenses montent plus vite que le bénéfice : +'.self::pct($expenses).', à '.fcfa($m['expenses']).'.', 'caisse');
        }

        if ($m['debt'] > 0 && $m['overdue'] / $m['debt'] >= 0.2) {
            $add(self::pct($m['overdue'] / $m['debt'] * 100).' de la dette des clients est en retard : '.fcfa($m['overdue']).' sur '.fcfa($m['debt']).'.', 'trocs-dettes');
        }

        foreach ($m['shortages'] as $s) {
            $add("{$s['model']} va manquer : {$s['sold']} vendus en 30 jours, ".($s['stock'] === 0 ? 'plus aucun en stock' : "{$s['stock']} en stock").'.', 'stock');
        }

        if ($m['sellableValue'] > 0 && $m['dormantValue'] / $m['sellableValue'] >= 0.2) {
            $add(self::pct($m['dormantValue'] / $m['sellableValue'] * 100)." de la valeur des appareils en vente dort depuis plus de {$m['dormantDays']} jours : ".fcfa($m['dormantValue']).'.', 'stock');
        }

        $stock = self::change($m['stockValue'], $m['stockValueBefore']);
        if ($enough && $stock !== null && $stock >= 20 && $sales !== null && $sales < 10) {
            $add('Le stock grossit plus vite que les ventes : sa valeur monte de '.self::pct($stock).', à '.fcfa($m['stockValue']).'.', 'stock');
        }

        foreach (count($m['shops']) > 1 ? $m['shops'] : [] as $shop) {
            $change = self::change($shop['profit'], $shop['profitBefore']);
            if ($shop['soldBefore'] >= self::MIN_SALES && $change !== null && $change <= -20) {
                $add("{$shop['shop']} décroche : bénéfice en baisse de ".self::pct($change).', à '.fcfa($shop['profit']).'.', 'boutiques');
            }
        }

        return $signals;
    }

    /** Variation en % ; null sans point de comparaison (rien avant, ou une perte avant). */
    public static function change(int $now, int $before): ?float
    {
        return $before > 0 ? round(($now - $before) / $before * 100, 6) : null;
    }

    private static function pct(float $value): string
    {
        return Section::format(abs($value), 'percent');
    }
}
