<?php

namespace App\Support\Reports;

use App\Models\User;

/** Liste des rapports, dans l'ordre d'affichage. */
class ReportRegistry
{
    private const REPORTS = [
        TrendReport::class, ShopComparisonReport::class, CashDayReport::class, ProfitReport::class,
        StockReport::class, DebtReport::class, SupplierDebtReport::class, PurchaseReport::class,
    ];

    /** @return list<Report> rapports permis à cet utilisateur */
    public static function for(User $user): array
    {
        return array_values(array_filter(array_map(fn (string $class) => new $class, self::REPORTS), fn (Report $report) => $report->allowed($user)));
    }

    public static function find(string $key): ?Report
    {
        foreach (self::REPORTS as $class) {
            $report = new $class;
            if ($report->key() === $key) {
                return $report;
            }
        }

        return null;
    }
}
