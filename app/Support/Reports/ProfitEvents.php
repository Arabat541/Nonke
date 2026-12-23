<?php

namespace App\Support\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Seule source du bénéfice : une ligne par événement, datée du jour où il a lieu. Une annulation ou un retour écrit
 * l'inverse à sa propre date, si bien qu'une période passée ne change plus.
 *
 * Colonnes : `at`, `shop_id`, `seller_id`, `sale_id`, `kind`, `item_type`, `item_id`, `units` (articles, signés),
 * `revenue`, `cost`, `condition`, `purchase_id`, `ref` (ordre stable). Bénéfice = revenue − cost.
 */
class ProfitEvents
{
    public const KINDS = [
        'vente' => 'Vente', 'annulation' => 'Vente annulée', 'remboursement' => 'Remboursé (SAV)',
        'retour' => 'Rendu (échange)', 'echange' => 'Donné en échange', 'reparation' => 'Réparation SAV',
    ];

    /** @param  list<int>  $shopIds  bornes comprises ; sans borne, depuis le début */
    public static function query(array $shopIds, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Builder
    {
        $within = fn (Builder $query, string $column) => $query
            ->when($from, fn ($q) => $q->where($column, '>=', $from->startOfDay()))
            ->when($to, fn ($q) => $q->where($column, '<=', $to->endOfDay()));

        $sales = fn () => DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')->whereIn('s.shop_id', $shopIds);

        $sold = $within($sales()->whereNotNull('s.paid_at'), 's.paid_at')->selectRaw(
            "s.paid_at AS at, s.shop_id, s.seller_id, s.id AS sale_id, 'vente' AS kind, i.item_type, i.item_id,
             CAST(i.quantity AS SIGNED) AS units, CAST(i.line_total AS SIGNED) AS revenue,
             CAST(i.unit_cost AS SIGNED) * CAST(i.quantity AS SIGNED) AS cost, i.condition, i.purchase_id, i.id AS ref"
        );

        // Une ligne rendue en SAV est déjà sortie du bénéfice par ce SAV.
        $cancelled = $within($sales()->where('s.status', 'annulee')->whereNotNull('s.paid_at')->whereNull('i.returned_at'), 's.cancelled_at')->selectRaw(
            "s.cancelled_at AS at, s.shop_id, s.seller_id, s.id AS sale_id, 'annulation' AS kind, i.item_type, i.item_id,
             -CAST(i.quantity AS SIGNED) AS units, -CAST(i.line_total AS SIGNED) AS revenue,
             -CAST(i.unit_cost AS SIGNED) * CAST(i.quantity AS SIGNED) AS cost, i.condition, i.purchase_id, i.id AS ref"
        );

        // L'appareil d'un SAV est celui de la ligne, ou le remplaçant du dernier échange : prix et coût suivent.
        $paidBefore = "(CAST(i.line_total AS SIGNED) + (SELECT COALESCE(SUM(x.complement), 0) FROM after_sales x
            WHERE x.sale_item_id = a.sale_item_id AND x.decision = 'echange' AND x.status = 'termine' AND x.id < a.id))";
        $afterSales = fn () => $within(DB::table('after_sales as a')
            ->join('sale_items as i', 'i.id', '=', 'a.sale_item_id')->join('sales as s', 's.id', '=', 'a.sale_id')
            ->leftJoin('after_sales as p', 'p.id', '=', DB::raw("(SELECT MAX(x.id) FROM after_sales x
                WHERE x.sale_item_id = a.sale_item_id AND x.decision = 'echange' AND x.status = 'termine' AND x.id < a.id)"))
            ->whereIn('a.shop_id', $shopIds)->where('a.status', 'termine'), 'a.closed_at');
        $condition = 'CASE WHEN p.id IS NULL THEN i.condition ELSE p.replacement_condition END AS `condition`';
        $purchase = 'CASE WHEN p.id IS NULL THEN i.purchase_id ELSE p.replacement_purchase_id END AS purchase_id';

        $returned = $afterSales()->whereIn('a.decision', ['remboursement', 'echange'])->selectRaw(
            "a.closed_at AS at, a.shop_id, s.seller_id, s.id AS sale_id,
             CASE WHEN a.decision = 'echange' THEN 'retour' ELSE 'remboursement' END AS kind, 'device' AS item_type, a.device_id AS item_id,
             -1 AS units, -{$paidBefore} AS revenue, -CAST(COALESCE(p.replacement_cost, i.unit_cost) AS SIGNED) AS cost,
             {$condition}, {$purchase}, a.id AS ref"
        );
        $given = $afterSales()->where('a.decision', 'echange')->selectRaw(
            "a.closed_at AS at, a.shop_id, s.seller_id, s.id AS sale_id, 'echange' AS kind, 'device' AS item_type,
             a.replacement_device_id AS item_id, 1 AS units, {$paidBefore} + CAST(COALESCE(a.complement, 0) AS SIGNED) AS revenue,
             CAST(a.replacement_cost AS SIGNED) AS cost, a.replacement_condition AS `condition`, a.replacement_purchase_id AS purchase_id, a.id AS ref"
        );
        $repaired = $afterSales()->where('a.repair_cost', '>', 0)->selectRaw(
            "a.closed_at AS at, a.shop_id, s.seller_id, s.id AS sale_id, 'reparation' AS kind, 'device' AS item_type, a.device_id AS item_id,
             0 AS units, 0 AS revenue, CAST(a.repair_cost AS SIGNED) AS cost, {$condition}, {$purchase}, a.id AS ref"
        );

        return DB::query()->fromSub(
            $sold->unionAll($cancelled)->unionAll($returned)->unionAll($given)->unionAll($repaired), 'e',
        );
    }

    /** Totaux d'une sélection : ventes, bénéfice, téléphones et accessoires vendus. */
    public const TOTALS = "COALESCE(SUM(e.revenue), 0) AS revenue, COALESCE(SUM(e.revenue - e.cost), 0) AS profit,
        COALESCE(SUM(CASE WHEN e.item_type = 'device' THEN e.units ELSE 0 END), 0) AS phones,
        COALESCE(SUM(CASE WHEN e.kind = 'vente' AND e.item_type = 'device' THEN 1 ELSE 0 END), 0) AS sold";
}
