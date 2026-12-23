<?php

namespace App\Support\Reports;

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\User;
use App\Support\ShopContext;
use Carbon\CarbonImmutable;

/** Stock d'aujourd'hui : appareils par statut, ancienneté, accessoires à commander. */
class StockReport extends Report
{
    /** Sortis pour de bon : pas dans ce rapport. */
    private const GONE = [DeviceStatus::Vendu, DeviceStatus::Rendu, DeviceStatus::RenduClient];

    public function key(): string
    {
        return 'stock';
    }

    public function title(): string
    {
        return 'Stock et alertes';
    }

    public function description(): string
    {
        return 'Appareils par statut et par ancienneté, accessoires sous le seuil.';
    }

    public function usesPeriod(): bool
    {
        return false;
    }

    public function filters(User $user, array $shopIds): array
    {
        $statuses = array_filter(DeviceStatus::cases(), fn (DeviceStatus $s) => ! in_array($s, self::GONE, true));

        return [
            'statut' => ['label' => 'Statut', 'options' => array_combine(array_column($statuses, 'value'), array_map(fn ($s) => $s->label(), $statuses))],
            'categorie' => ['label' => 'Catégorie', 'options' => PhoneModel::CATEGORIES + ['accessoire' => 'Accessoire']],
        ];
    }

    public function sections(ReportFilters $filters, User $user): array
    {
        $names = $this->shopNames();
        $costs = $user->can('marges.voir');
        $category = $filters->value('categorie');
        $hide = fn (array $columns, array $keys) => $costs ? $columns : array_diff_key($columns, array_flip($keys));
        $sections = [];

        if ($category !== 'accessoire') {
            $devices = fn () => Device::withoutGlobalScopes()->whereIn('devices.shop_id', $filters->shopIds)->whereNotIn('devices.status', self::GONE)
                ->when($filters->value('statut'), fn ($q, $status) => $q->where('devices.status', $status))
                ->when($category, fn ($q) => $q->whereIn('devices.phone_model_id', PhoneModel::where('category', $category)->select('id')));

            $statuses = $devices()->toBase()->groupBy('status')->selectRaw('status, COUNT(*) AS n, SUM(acquisition_cost + repair_cost) AS value')->get()->keyBy('status');
            $rows = collect(DeviceStatus::cases())->filter(fn ($s) => isset($statuses[$s->value]))->map(fn ($s) => [
                'status' => $s->label(), 'count' => (int) $statuses[$s->value]->n, 'value' => (int) $statuses[$s->value]->value,
            ])->values()->all();
            $sections[] = new Section('Appareils par statut', $hide(['status' => ['Statut', 'text'], 'count' => ['Nombre', 'int'], 'value' => ['Valeur au prix de revient', 'money']], ['value']),
                $rows, total: $this->sum($rows, ['count', 'value'], ['status' => 'Total']), empty: 'Aucun appareil.');

            $entered = self::entryDate();
            $sections[] = new Section('Appareils, les plus anciens d\'abord', $hide($this->columns($filters, [
                'model' => ['Modèle', 'text'], 'imei' => ['IMEI', 'text'], 'shop' => ['Boutique', 'text'], 'status' => ['Statut', 'text'], 'condition' => ['État', 'text'],
                'since' => ['Dans la boutique depuis', 'date'], 'days' => ['Jours', 'int'], 'cost' => ['Prix de revient', 'money'], 'price' => ['Prix de vente', 'money'],
            ]), ['cost']), $devices()->with('phoneModel')->select('devices.*')->selectRaw("{$entered} AS entered_at")->orderBy('entered_at')->orderBy('devices.id'),
                fn ($page) => $page->map(fn (Device $d) => [
                    'model' => trim($d->phoneModel->label().' '.$d->storage), 'imei' => $d->imei, 'shop' => $names[$d->shop_id], 'status' => $d->status->label(),
                    'condition' => $d->condition->label(), 'since' => $d->entered_at, 'days' => (int) CarbonImmutable::parse($d->entered_at)->startOfDay()->diffInDays(today()),
                    'cost' => $d->costPrice(), 'price' => $d->sale_price,
                    '_url' => app(ShopContext::class)->shopId() === null || app(ShopContext::class)->shopId() === $d->shop_id ? route('appareils.show', $d->id) : null,
                ]), empty: 'Aucun appareil.');
        }

        // Le statut est celui d'un appareil : choisi, il laisse les accessoires de côté.
        if ($filters->value('statut') === null && ($category === null || $category === 'accessoire')) {
            $products = fn () => Product::withoutGlobalScopes()->whereIn('shop_id', $filters->shopIds);
            $totals = $products()->toBase()->selectRaw('COALESCE(SUM(quantity), 0) AS units, COALESCE(SUM(quantity * average_cost), 0) AS value')->first();
            $sections[] = new Section('Accessoires en stock', $hide(['label' => ['Accessoires', 'text'], 'units' => ['Quantité', 'int'], 'value' => ['Valeur au coût moyen', 'money']], ['value']),
                [['label' => 'Toutes les pièces', 'units' => (int) $totals->units, 'value' => (int) $totals->value]]);
            $sections[] = new Section('Accessoires à commander', $this->columns($filters, [
                'name' => ['Accessoire', 'text'], 'shop' => ['Boutique', 'text'], 'quantity' => ['En stock', 'int'], 'threshold' => ['Seuil', 'int'],
            ]), $products()->with('accessory')->where('alert_threshold', '>', 0)->whereColumn('quantity', '<=', 'alert_threshold')->orderBy('quantity')->orderBy('id'),
                fn ($page) => $page->map(fn (Product $p) => ['name' => $p->accessory->name, 'shop' => $names[$p->shop_id], 'quantity' => $p->quantity, 'threshold' => $p->alert_threshold]),
                empty: 'Aucun accessoire au seuil ou en dessous.');
        }

        return $sections;
    }

    /** Dernière entrée de l'appareil dans sa boutique actuelle ; sans mouvement, la création de sa fiche. */
    public static function entryDate(): string
    {
        return "COALESCE((SELECT MAX(m.created_at) FROM stock_movements m WHERE m.item_type = 'device' AND m.item_id = devices.id
            AND m.shop_id = devices.shop_id AND m.type IN ('achat', 'troc', 'transfert_entree', 'remplacement_fournisseur')), devices.created_at)";
    }
}
