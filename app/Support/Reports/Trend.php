<?php

namespace App\Support\Reports;

use App\Enums\CreditState;
use App\Enums\DeviceStatus;
use App\Models\CreditPlan;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Shop;
use App\Models\User;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Chiffres de la page Évolution, pour une liste de boutiques et une période. */
class Trend
{
    public readonly array $kpis;

    /** @var list<array<string, mixed>> une ligne par pas, du plus ancien au plus récent */
    public readonly array $steps;

    /** @var list<array{text: string, report: string}> */
    public readonly array $signals;

    public readonly array $topModels;

    public readonly array $dormant;

    public readonly array $shops;

    public readonly array $sellers;

    public readonly array $losses;

    /** Jours de vente que couvre le stock d'appareils, au rythme des 30 derniers jours. */
    public readonly ?int $coverage;

    public readonly int $dormantDays;

    /** Vrai si la boutique avait déjà des ventes, du stock ou des dettes : un 0 d'avant est alors une vraie valeur. */
    public readonly bool $hasPast;

    private const INCOME = ['vente', 'acompte', 'echeance', 'complement_sav', 'remboursement'];

    /** @param  list<int>  $shopIds */
    public function __construct(private readonly array $shopIds, public readonly TrendPeriod $period)
    {
        $p = $period;
        $start = $p->steps[0]['from']->min($p->previousFrom);
        $this->dormantDays = (int) app(Settings::class)->get('stock_dormant_jours');

        $profit = $this->dailyProfit($start, $p->to);
        [$expenses, $gaps, $income] = array_map(fn (array $types) => Timeline::cash($shopIds, $types), [['depense'], ['ecart_cloture', 'ecart_collecte'], self::INCOME]);
        $penalties = Timeline::penalties($shopIds);
        $customers = Timeline::customerDebt($shopIds);
        $suppliers = Timeline::supplierDebt($shopIds);
        $devices = Timeline::devices($shopIds, $start->subDay());
        $parts = Timeline::accessories($shopIds);
        // Les accessoires partent de leur valeur d'aujourd'hui : leur coût moyen arrondi ne se reconstruit pas au franc.
        $partsNow = (int) DB::table('products')->whereIn('shop_id', $shopIds)->sum(DB::raw('quantity * average_cost'));
        $partsDrift = $partsNow - (int) $parts->sum('value');
        $stockValue = fn (CarbonImmutable $on) => Timeline::at($devices, $on) + Timeline::at($parts, $on) + ($parts->where('day', '<=', $on->toDateString())->isEmpty() ? 0 : $partsDrift);

        $flows = array_map(fn (array $types) => $devices->whereIn('type', $types)->values(), Timeline::FLOWS);

        $figures = function (CarbonImmutable $from, CarbonImmutable $to) use ($profit, $expenses, $gaps, $income, $penalties, $customers, $suppliers, $devices, $parts, $stockValue, $flows): array {
            $sum = fn (string $column) => Timeline::between($profit, $from, $to, $column);
            $spent = -Timeline::between($expenses, $from, $to);
            $row = [
                'sales' => $sum('revenue'), 'profit' => $sum('profit'), 'phones' => $sum('phones'), 'sold' => $sum('sold'),
                'cashSales' => $sum('sold') - $sum('trades') - $sum('credits'), 'trades' => $sum('trades'), 'credits' => $sum('credits'),
                'expenses' => $spent, 'penalties' => Timeline::between($penalties, $from, $to), 'gaps' => Timeline::between($gaps, $from, $to),
                'income' => Timeline::between($income, $from, $to),
                'customerDebt' => Timeline::at($customers, $to), 'supplierDebt' => Timeline::at($suppliers, $to),
                'stockDevices' => Timeline::at($devices, $to, 'units'), 'stockParts' => Timeline::at($parts, $to, 'units'), 'stockValue' => $stockValue($to),
            ];
            $row['result'] = $row['profit'] + $row['penalties'] - $spent + $row['gaps'];
            $row['margin'] = $row['sales'] > 0 ? $row['profit'] / $row['sales'] * 100 : null;
            foreach ($flows as $name => $moves) {
                $row["flow_{$name}"] = Timeline::between($moves, $from, $to, 'units');
            }

            return $row;
        };

        $this->steps = array_map(fn (array $step) => ['label' => $step['label']] + $figures($step['from'], $step['to']), $p->steps);
        $now = $figures($p->from, $p->to);
        $before = $figures($p->previousFrom, $p->previousTo);

        $this->hasPast = (bool) array_filter($before);

        $plans = CreditPlan::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->where('state', CreditState::EnCours)
            ->with(['installments' => fn ($q) => $q->withoutGlobalScope('shop')])->get();
        [$debtToday, $overdue] = [$plans->sum->balance(), $plans->sum(fn ($plan) => $plan->overdue()->sum(fn ($i) => $i->remaining()))];

        $this->kpis = [
            self::kpi('Ventes', $now['sales'], $before['sales'], true, self::count($now['phones'], 'téléphone')),
            self::kpi('Bénéfice sur ventes', $now['profit'], $before['profit'], true, $now['margin'] === null ? null : Section::format($now['margin'], 'percent').' des ventes'),
            self::kpi('Résultat estimé', $now['result'], $before['result'], true, 'après '.fcfa($now['expenses']).' de dépenses'),
            self::kpi('Dette des clients', $now['customerDebt'], $before['customerDebt'], false, $overdue > 0 ? "dont en retard aujourd'hui : ".fcfa($overdue) : "aucun retard aujourd'hui"),
            self::kpi('Dette aux fournisseurs', $now['supplierDebt'], $before['supplierDebt'], false, null),
            self::kpi('Valeur du stock', $now['stockValue'], $before['stockValue'], null, self::count($now['stockDevices'], 'appareil').' en boutique'),
        ];

        $sellable = $this->sellable();
        $sales30 = $this->soldByModel(CarbonImmutable::today()->subDays(29), CarbonImmutable::today());
        $this->topModels = $this->topModels($sellable);
        [$this->dormant, $dormantValue] = $this->dormant();
        $this->shops = $this->ranking('shop_id', $this->shopNames());
        $this->sellers = $this->ranking('seller_id', User::pluck('name', 'id')->all());
        $this->losses = $this->losses($devices, $parts);

        $sold30 = (int) $sales30->sum('units');
        $stock = (int) $sellable->sum('n');
        $this->coverage = $sold30 > 0 ? (int) floor($stock / ($sold30 / 30)) : null;

        $this->signals = TrendSignals::for([
            'sales' => $now['sales'], 'salesBefore' => $before['sales'], 'soldBefore' => $before['sold'], 'profit' => $now['profit'], 'profitBefore' => $before['profit'],
            'expenses' => $now['expenses'], 'expensesBefore' => $before['expenses'], 'debt' => $debtToday, 'overdue' => $overdue,
            'stockValue' => $now['stockValue'], 'stockValueBefore' => $stockValue($p->from->subDay()),
            'dormantValue' => $dormantValue, 'sellableValue' => (int) $sellable->sum('value'), 'dormantDays' => $this->dormantDays,
            'shortages' => $this->shortages($sales30, $sellable),
            'shops' => array_map(fn ($s) => ['shop' => $s['name'], 'profit' => $s['profit'], 'profitBefore' => $s['profitBefore'], 'soldBefore' => $s['soldBefore']], $this->shops),
        ]);
    }

    private static function kpi(string $label, int $value, int $before, ?bool $upIsGood, ?string $detail): array
    {
        return compact('label', 'value', 'before', 'upIsGood', 'detail') + ['change' => TrendSignals::change($value, $before)];
    }

    private static function count(int $n, string $word): string
    {
        return Section::format($n, 'int').' '.$word.(abs($n) > 1 ? 's' : '');
    }

    private function dailyProfit(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        // `sold`, `trades` et `credits` comptent les téléphones remis, sans retirer les retours.
        return ProfitEvents::query($this->shopIds, $from, $to)
            ->leftJoin('trade_ins as t', 't.sale_id', '=', 'e.sale_id')->leftJoin('credit_plans as c', 'c.sale_id', '=', 'e.sale_id')
            ->groupByRaw('DATE(e.at)')->selectRaw('DATE(e.at) AS day, '.ProfitEvents::TOTALS.",
                SUM(CASE WHEN e.kind = 'vente' AND e.item_type = 'device' AND t.id IS NOT NULL THEN 1 ELSE 0 END) AS trades,
                SUM(CASE WHEN e.kind = 'vente' AND e.item_type = 'device' AND c.id IS NOT NULL THEN 1 ELSE 0 END) AS credits")->get();
    }

    /** Appareils en vente aujourd'hui, par modèle : `n`, `value`. */
    private function sellable(): Collection
    {
        return Device::withoutGlobalScopes()->toBase()->whereIn('shop_id', $this->shopIds)->whereIn('status', array_column(DeviceStatus::sellable(), 'value'))
            ->groupBy('phone_model_id')->selectRaw('phone_model_id, COUNT(*) AS n, SUM(acquisition_cost + repair_cost) AS value')->get()->keyBy('phone_model_id');
    }

    private function soldByModel(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return ProfitEvents::query($this->shopIds, $from, $to)->where('e.item_type', 'device')->join('devices as d', 'd.id', '=', 'e.item_id')
            ->groupBy('d.phone_model_id')->selectRaw('d.phone_model_id, SUM(e.units) AS units, SUM(e.revenue) AS revenue, SUM(e.revenue - e.cost) AS profit')->get()->keyBy('phone_model_id');
    }

    private function topModels(Collection $sellable): array
    {
        $rows = $this->soldByModel($this->period->from, $this->period->to)->where('profit', '>', 0)->sortByDesc('profit')->take(10);
        $names = $this->modelNames($rows->keys());

        return $rows->map(fn ($r, $id) => [
            'model' => $names[$id], 'units' => (int) $r->units, 'revenue' => (int) $r->revenue, 'profit' => (int) $r->profit, 'stock' => (int) ($sellable[$id]->n ?? 0),
        ])->values()->all();
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} les 10 modèles qui dorment le plus, et la valeur de tous */
    private function dormant(): array
    {
        $rows = DB::query()->fromSub(
            Device::withoutGlobalScopes()->toBase()->whereIn('shop_id', $this->shopIds)->whereIn('status', array_column(DeviceStatus::sellable(), 'value'))
                ->selectRaw('phone_model_id, acquisition_cost + repair_cost AS cost, '.StockReport::entryDate().' AS entered_at'), 'd',
        )->where('d.entered_at', '<', today()->subDays($this->dormantDays))->groupBy('d.phone_model_id')
            ->selectRaw('d.phone_model_id, COUNT(*) AS n, SUM(d.cost) AS value, MIN(d.entered_at) AS oldest')->orderByDesc('value')->get();
        $names = $this->modelNames($rows->pluck('phone_model_id'));

        return [$rows->take(10)->map(fn ($r) => [
            'model' => $names[$r->phone_model_id], 'units' => (int) $r->n, 'value' => (int) $r->value, 'days' => (int) CarbonImmutable::parse($r->oldest)->startOfDay()->diffInDays(today()),
        ])->all(), (int) $rows->sum('value')];
    }

    private function ranking(string $column, array $names): array
    {
        $totals = fn ($from, $to) => ProfitEvents::query($this->shopIds, $from, $to)->groupBy("e.{$column}")->selectRaw("e.{$column} AS id, ".ProfitEvents::TOTALS)->get()->keyBy('id');
        $now = $totals($this->period->from, $this->period->to);
        $before = $totals($this->period->previousFrom, $this->period->previousTo);
        $ids = $column === 'shop_id' ? collect($this->shopIds) : $now->keys()->merge($before->keys())->unique();

        return $ids->map(fn ($id) => [
            'name' => $names[$id] ?? '–', 'phones' => (int) ($now[$id]->phones ?? 0), 'revenue' => (int) ($now[$id]->revenue ?? 0), 'profit' => (int) ($now[$id]->profit ?? 0),
            'profitBefore' => (int) ($before[$id]->profit ?? 0), 'soldBefore' => (int) ($before[$id]->sold ?? 0),
            'change' => TrendSignals::change((int) ($now[$id]->profit ?? 0), (int) ($before[$id]->profit ?? 0)),
        ])->sortByDesc('profit')->values()->all();
    }

    private function losses(Collection $devices, Collection $parts): array
    {
        [$from, $to] = [$this->period->from, $this->period->to];
        $net = fn (Collection $moves, string $column) => Timeline::between($moves->whereIn('type', Timeline::FLOWS['ecarts']), $from, $to, $column);
        // Perdu en transfert : l'appareil était déjà sorti, le stock ne bouge pas mais il manque bien.
        $transfer = DB::table('stock_movements')->whereIn('shop_id', $this->shopIds)->where('item_type', 'device')->where('type', 'perte')->where('document_type', 'transfer')
            ->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])->selectRaw('COUNT(*) AS n, COALESCE(SUM(unit_cost), 0) AS value')->first();

        return [
            ['label' => 'Téléphones perdus, moins les retrouvés', 'units' => (int) $transfer->n - $net($devices, 'units'), 'value' => (int) $transfer->value - $net($devices, 'value')],
            ['label' => 'Accessoires manquants, moins les surplus', 'units' => -$net($parts, 'units'), 'value' => -$net($parts, 'value')],
        ];
    }

    private function shortages(Collection $sold, Collection $sellable): array
    {
        $rows = $sold->filter(fn ($r, $id) => $r->units >= 3 && ($sellable[$id]->n ?? 0) / ($r->units / 30) < 7)->sortByDesc('units')->take(5);
        $names = $this->modelNames($rows->keys());

        return $rows->map(fn ($r, $id) => ['model' => $names[$id], 'sold' => (int) $r->units, 'stock' => (int) ($sellable[$id]->n ?? 0)])->values()->all();
    }

    private function modelNames(Collection $ids): array
    {
        return PhoneModel::findMany($ids)->mapWithKeys(fn (PhoneModel $m) => [$m->id => $m->label()])->all();
    }

    private function shopNames(): array
    {
        return Shop::findMany($this->shopIds)->mapWithKeys(fn (Shop $s) => [$s->id => $s->displayName()])->all();
    }
}
