<?php

namespace App\Support\Reports;

use App\Enums\CreditState;
use App\Enums\DeviceCondition;
use App\Models\CreditPlan;
use App\Models\Device;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Bénéfice de chaque téléphone sorti ou revenu dans la période, accessoires sur une ligne. */
class ProfitReport extends Report
{
    public function key(): string
    {
        return 'benefice';
    }

    public function title(): string
    {
        return 'Bénéfice par téléphone';
    }

    public function description(): string
    {
        return 'Prix de revient, prix de vente et bénéfice de chaque appareil.';
    }

    public function allowed(User $user): bool
    {
        return parent::allowed($user) && $user->can('marges.voir');
    }

    public function filters(User $user, array $shopIds): array
    {
        return [
            'etat' => ['label' => 'État', 'options' => ['neuf' => 'Neuf', 'occasion' => 'Occasion']],
            'vendeur' => ['label' => 'Vendeur', 'options' => $this->sellers($shopIds)],
            // Les clés numériques sont des fournisseurs ; un appareil sans facture vient d'un troc.
            'fournisseur' => ['label' => 'Fournisseur', 'options' => ['troc' => 'Troc'] + $this->suppliers($shopIds)],
        ];
    }

    public function sections(ReportFilters $filters, User $user): array
    {
        $names = $this->shopNames();
        $events = $this->events($filters);
        $sums = $events()->groupBy('e.item_type')->selectRaw('e.item_type, SUM(e.units) AS units, SUM(e.revenue) AS revenue, SUM(e.cost) AS cost, COUNT(*) AS n')->get()->keyBy('item_type');
        $rows = [['label' => 'Téléphones et tablettes'] + $this->profit($sums->get('device'))];
        if ($filters->value('etat') === null && $filters->value('fournisseur') === null) {
            $rows[] = ['label' => 'Accessoires'] + $this->profit($sums->get('product'));
        }

        return [
            new Section('Total de la période', [
                'label' => ['Articles', 'text'], 'units' => ['Nombre', 'int'], 'revenue' => ['Ventes', 'money'], 'cost' => ['Coûts', 'money'], 'profit' => ['Bénéfice', 'money'],
            ], $rows, total: $this->sum($rows, ['units', 'revenue', 'cost', 'profit'], ['label' => 'Total']),
                note: 'Avant loyer, salaires et autres dépenses. Les réparations SAV sont dans les coûts. Une annulation ou un retour est retiré à sa propre date.'),
            new Section('Détail par téléphone', $this->columns($filters, [
                'model' => ['Modèle', 'text'], 'at' => ['Date', 'date'], 'profit' => ['Bénéfice', 'money'], 'revenue' => ['Prix de vente', 'money'], 'cost' => ['Prix de revient', 'money'],
                'due' => ['Reste dû', 'money'], 'kind' => ['Événement', 'text'], 'imei' => ['IMEI', 'text'], 'condition' => ['État', 'text'], 'supplier' => ['Fournisseur', 'text'],
                'seller' => ['Vendeur', 'text'], 'shop' => ['Boutique', 'text'],
            ]), $events()->where('e.item_type', 'device')->orderByDesc('e.at')->orderByDesc('e.ref')->orderBy('e.kind'),
                fn (Collection $page) => $this->rows($page, $user, $names), empty: 'Aucun téléphone vendu dans cette période.', count: (int) ($sums->get('device')->n ?? 0)),
        ];
    }

    /** @return \Closure(): Builder */
    private function events(ReportFilters $filters): \Closure
    {
        $supplier = $filters->value('fournisseur');

        return fn () => ProfitEvents::query($filters->shopIds, $filters->from, $filters->to)
            ->when($filters->value('etat'), fn ($q, $condition) => $q->where('e.condition', $condition))
            ->when($filters->value('vendeur'), fn ($q, $seller) => $q->where('e.seller_id', $seller))
            ->when($supplier === 'troc', fn ($q) => $q->where('e.item_type', 'device')->whereNull('e.purchase_id'))
            ->when($supplier !== null && $supplier !== 'troc', fn ($q) => $q->whereIn('e.purchase_id', DB::table('purchases')->where('supplier_id', $supplier)->select('id')));
    }

    private function profit(?object $sums): array
    {
        [$units, $revenue, $cost] = [(int) ($sums->units ?? 0), (int) ($sums->revenue ?? 0), (int) ($sums->cost ?? 0)];

        return ['units' => $units, 'revenue' => $revenue, 'cost' => $cost, 'profit' => $revenue - $cost];
    }

    private function rows(Collection $page, User $user, array $names): Collection
    {
        $devices = Device::withoutGlobalScopes()->with('phoneModel')->findMany($page->pluck('item_id')->unique())->keyBy('id');
        $sales = Sale::withoutGlobalScopes()->with('seller')->findMany($page->pluck('sale_id')->unique())->keyBy('id');
        $suppliers = DB::table('purchases as p')->join('suppliers as s', 's.id', '=', 'p.supplier_id')->whereIn('p.id', $page->pluck('purchase_id')->filter()->unique())->pluck('s.name', 'p.id');
        $due = CreditPlan::withoutGlobalScopes()->whereIn('sale_id', $sales->keys())->where('state', CreditState::EnCours)
            ->with(['installments' => fn ($q) => $q->withoutGlobalScope('shop')->with('allocations')])->get()->keyBy('sale_id');

        return $page->map(function ($event) use ($devices, $sales, $suppliers, $due, $user, $names) {
            $device = $devices[$event->item_id];

            return [
                'at' => $event->at, 'shop' => $names[$event->shop_id], 'model' => trim($device->phoneModel->label().' '.$device->storage), 'imei' => $device->imei,
                'kind' => ProfitEvents::KINDS[$event->kind], 'condition' => DeviceCondition::tryFrom((string) $event->condition)?->label(),
                'supplier' => $event->purchase_id ? ($suppliers[$event->purchase_id] ?? null) : 'Troc', 'seller' => $sales[$event->sale_id]->seller?->name,
                'cost' => (int) $event->cost, 'revenue' => (int) $event->revenue, 'profit' => (int) $event->revenue - (int) $event->cost,
                'due' => in_array($event->kind, ['vente', 'echange'], true) ? $due->get($event->sale_id)?->owed() : null,
                '_url' => $this->link($user, $event->shop_id, 'ventes.vendre', 'ventes.show', $event->sale_id),
            ];
        });
    }
}
