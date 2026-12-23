<?php

namespace App\Support\Reports;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Les boutiques côte à côte sur une période. */
class ShopComparisonReport extends Report
{
    public function key(): string
    {
        return 'boutiques';
    }

    public function title(): string
    {
        return 'Comparaison des boutiques';
    }

    public function description(): string
    {
        return 'Ventes, bénéfice, trocs et crédits de chaque boutique.';
    }

    public function allowed(User $user): bool
    {
        return parent::allowed($user) && $user->can('marges.voir') && count(ReportFilters::shopsOf($user)) > 1;
    }

    public function sections(ReportFilters $filters, User $user): array
    {
        $within = [$filters->from->startOfDay(), $filters->to->endOfDay()];
        $totals = ProfitEvents::query($filters->shopIds, $filters->from, $filters->to)->groupBy('e.shop_id')->selectRaw('e.shop_id, '.ProfitEvents::TOTALS)->get()->keyBy('shop_id');
        $trades = DB::table('trade_ins as t')->join('sales as s', 's.id', '=', 't.sale_id')->whereIn('s.shop_id', $filters->shopIds)->whereBetween('s.paid_at', $within)
            ->groupBy('s.shop_id')->selectRaw('s.shop_id, COUNT(*) AS n')->pluck('n', 'shop_id');
        $credits = DB::table('credit_plans')->whereIn('shop_id', $filters->shopIds)->whereBetween('signed_at', $within)->groupBy('shop_id')->selectRaw('shop_id, COUNT(*) AS n')->pluck('n', 'shop_id');

        $rows = collect($this->shopNames())->only($filters->shopIds)->map(fn ($name, $id) => [
            'shop' => $name, 'revenue' => (int) ($totals[$id]->revenue ?? 0), 'phones' => (int) ($totals[$id]->phones ?? 0), 'profit' => (int) ($totals[$id]->profit ?? 0),
            'margin' => ($totals[$id]->revenue ?? 0) > 0 ? $totals[$id]->profit / $totals[$id]->revenue * 100 : null, 'trades' => (int) ($trades[$id] ?? 0), 'credits' => (int) ($credits[$id] ?? 0),
        ])->sortByDesc('profit')->values()->all();
        $total = $this->sum($rows, ['revenue', 'phones', 'profit', 'trades', 'credits'], ['shop' => 'Total']);
        $total['margin'] = $total['revenue'] > 0 ? $total['profit'] / $total['revenue'] * 100 : null;

        return [new Section('Boutiques', [
            'shop' => ['Boutique', 'text'], 'revenue' => ['Ventes', 'money'], 'phones' => ['Téléphones vendus', 'int'], 'profit' => ['Bénéfice', 'money'], 'margin' => ['Marge', 'percent'],
            'trades' => ['Trocs', 'int'], 'credits' => ['Crédits accordés', 'int'],
        ], $rows, total: $total, note: 'Bénéfice avant dépenses. Les retours et annulations sont retirés des ventes et du nombre de téléphones.')];
    }
}
