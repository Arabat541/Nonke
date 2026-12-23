<?php

namespace App\Support\Reports;

use App\Enums\DeviceStatus;
use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stock et dettes reconstitués à une date passée, à partir de ce qui a été écrit jour par jour : mouvements de stock,
 * contrats et paiements de crédit, grand livre fournisseur. Rien n'est copié chaque nuit.
 */
class Timeline
{
    /** Statuts d'un appareil présent en boutique. */
    private const PRESENT = [DeviceStatus::EnStock, DeviceStatus::PretAVendre, DeviceStatus::AReparer];

    /** Familles de mouvements, dans l'ordre d'affichage. */
    public const FLOWS = [
        'entrees' => ['achat', 'troc', 'remplacement_fournisseur'],
        'ventes' => ['vente', 'annulation', 'sav', 'troc_rendu'],
        'transferts' => ['transfert_sortie', 'transfert_entree', 'transfert_retour'],
        'fournisseurs' => ['retour_fournisseur'],
        'ecarts' => ['perte', 'ajustement'],
    ];

    /**
     * Entrées et sorties d'appareils par jour et par type : `day`, `type`, `units`, `value`.
     *
     * Un appareil compte de son entrée à sa sortie de la boutique. Deux traces de quantité 0 changent pourtant sa présence :
     * perdu à l'inventaire (il était là) et retrouvé (il revient) ; perdu en transfert, il était déjà sorti. Tout son séjour
     * vaut son prix de revient à la sortie, ou celui d'aujourd'hui s'il est encore là : la somme retombe toujours sur 0.
     *
     * Avec $from, seuls les mouvements depuis cette date sont lus, et une ligne « ouverture » la veille donne le stock d'alors :
     * celui d'aujourd'hui moins tout ce qui a bougé depuis. Le temps de lecture ne grandit donc pas avec les années.
     *
     * @param  list<int>  $shopIds
     */
    public static function devices(array $shopIds, ?CarbonImmutable $from = null): Collection
    {
        $delta = "CASE WHEN m.quantity <> 0 THEN m.quantity
            WHEN m.type = 'perte' AND m.document_type = 'inventory' THEN -1 WHEN m.type = 'ajustement' THEN 1 ELSE 0 END";
        $cost = 'CAST(d.acquisition_cost + d.repair_cost AS SIGNED)';
        $moves = fn () => DB::table('stock_movements as m')->join('devices as d', 'd.id', '=', 'm.item_id')
            ->where('m.item_type', 'device')->whereIn('m.shop_id', $shopIds)->whereRaw("({$delta}) <> 0")
            ->when($from, fn ($q) => $q->where('m.created_at', '>=', $from->startOfDay()));

        // Presque tous les appareils sont sortis à leur coût d'aujourd'hui : une lecture simple suffit.
        $days = $moves()->groupByRaw('DATE(m.created_at), m.type')
            ->selectRaw("DATE(m.created_at) AS day, m.type, SUM({$delta}) AS units, SUM(({$delta}) * {$cost}) AS value")->get();

        // Les autres (racheté plus tard, réparé ou corrigé après une sortie) reçoivent l'écart avec le coût de chaque séjour.
        $changed = $moves()->whereRaw("({$delta}) < 0 AND CAST(m.unit_cost AS SIGNED) <> {$cost}")->distinct()->pluck('m.item_id');
        $stays = $moves()->whereIntegerInRaw('m.item_id', $changed)->selectRaw("DATE(m.created_at) AS day, m.type, {$delta} AS units, CAST(m.unit_cost AS SIGNED) AS unit_cost, {$cost} AS cost,
            LEAD(CAST(m.unit_cost AS SIGNED)) OVER (PARTITION BY m.shop_id, m.item_id ORDER BY m.id) AS exit_cost");

        $days = $days->concat($changed->isEmpty() ? [] : DB::query()->fromSub($stays, 'x')->groupBy('x.day', 'x.type')
            ->selectRaw('x.day, x.type, 0 AS units, SUM(x.units * (CASE WHEN x.units < 0 THEN x.unit_cost ELSE COALESCE(x.exit_cost, x.cost) END - x.cost)) AS value')->get());

        if ($from !== null) {
            $now = Device::withoutGlobalScopes()->toBase()->whereIn('shop_id', $shopIds)->whereIn('status', array_column(self::PRESENT, 'value'))
                ->selectRaw('COUNT(*) AS units, COALESCE(SUM(acquisition_cost + repair_cost), 0) AS value')->first();
            $days->push((object) ['day' => $from->subDay()->toDateString(), 'type' => 'ouverture', 'units' => (int) $now->units - (int) $days->sum('units'), 'value' => (int) $now->value - (int) $days->sum('value')]);
        }

        return $days;
    }

    /** Mouvements d'accessoires par jour et par type, mêmes colonnes. @param list<int> $shopIds */
    public static function accessories(array $shopIds): Collection
    {
        return DB::table('stock_movements as m')->where('m.item_type', 'product')->whereIn('m.shop_id', $shopIds)
            ->groupByRaw('DATE(m.created_at), m.type')->orderByRaw('DATE(m.created_at)')
            ->selectRaw('DATE(m.created_at) AS day, m.type, SUM(m.quantity) AS units, SUM(m.quantity * CAST(m.unit_cost AS SIGNED)) AS value')
            ->get();
    }

    /**
     * Dette des clients sur le prix, sans les pénalités : contrats signés, moins les échéances payées, moins ce qui n'est
     * plus dû quand un crédit s'arrête. `day`, `value`.
     *
     * @param  list<int>  $shopIds
     */
    public static function customerDebt(array $shopIds): Collection
    {
        $plans = fn () => DB::table('credit_plans as c')->join('sales as s', 's.id', '=', 'c.sale_id')
            ->whereIn('c.shop_id', $shopIds)->whereNotNull('c.signed_at');
        $paid = '(SELECT COALESCE(SUM(p.principal), 0) FROM credit_payments p WHERE p.credit_plan_id = c.id)';

        $signed = $plans()->selectRaw('DATE(c.signed_at) AS day, CAST(s.total AS SIGNED) - CAST(c.deposit AS SIGNED) AS amount');
        $payments = DB::table('credit_payments as p')->whereIn('p.shop_id', $shopIds)->selectRaw('DATE(p.created_at) AS day, -p.principal AS amount');
        $stopped = $plans()->whereIn('c.state', ['retracte', 'annule', 'rembourse'])->whereNotNull('c.closed_at')
            ->selectRaw("DATE(c.closed_at) AS day, -(CAST(s.total AS SIGNED) - CAST(c.deposit AS SIGNED) - {$paid}) AS amount");

        return self::daily($signed->unionAll($payments)->unionAll($stopped));
    }

    /** Reste dû aux fournisseurs (les avoirs disponibles restent à part). @param list<int> $shopIds */
    public static function supplierDebt(array $shopIds): Collection
    {
        return self::daily(DB::table('supplier_ledger_entries')->whereIn('shop_id', $shopIds)->whereNotNull('purchase_id')
            ->selectRaw('DATE(created_at) AS day, amount'));
    }

    /**
     * Pénalités de retard encaissées par jour ; rendues, elles sont retirées au jour de l'annulation de la vente.
     *
     * @param  list<int>  $shopIds
     */
    public static function penalties(array $shopIds): Collection
    {
        $paid = DB::table('credit_payments')->whereIn('shop_id', $shopIds)->where('penalty', '<>', 0)
            ->selectRaw('DATE(created_at) AS day, penalty AS amount');
        $returned = DB::table('credit_payments as p')->join('credit_plans as c', 'c.id', '=', 'p.credit_plan_id')
            ->whereIn('p.shop_id', $shopIds)->where('c.state', 'annule')->where('p.penalty', '<>', 0)
            ->selectRaw('DATE(c.closed_at) AS day, -p.penalty AS amount');

        return self::daily($paid->unionAll($returned));
    }

    /** Caisse par jour pour ces types, tiroir et coffre. @param list<int> $shopIds @param list<string> $types */
    public static function cash(array $shopIds, array $types): Collection
    {
        return self::daily(DB::table('cash_movements')->whereIn('shop_id', $shopIds)->whereIn('type', $types)
            ->selectRaw('DATE(created_at) AS day, amount'));
    }

    /** Somme jusqu'à cette date comprise. */
    public static function at(Collection $days, CarbonImmutable $date, string $column = 'value'): int
    {
        return self::between($days, null, $date, $column);
    }

    /** Somme entre deux dates comprises. */
    public static function between(Collection $days, ?CarbonImmutable $from, CarbonImmutable $to, string $column = 'value'): int
    {
        // Boucle simple : la page Évolution fait ce calcul des centaines de fois.
        [$first, $last, $sum] = [$from?->toDateString() ?? '', $to->toDateString(), 0];
        foreach ($days as $row) {
            if ($row->day >= $first && $row->day <= $last) {
                $sum += (int) $row->{$column};
            }
        }

        return $sum;
    }

    private static function daily(Builder $rows): Collection
    {
        return DB::query()->fromSub($rows, 'r')->groupBy('r.day')->orderBy('r.day')->selectRaw('r.day, SUM(r.amount) AS value')->get();
    }
}
