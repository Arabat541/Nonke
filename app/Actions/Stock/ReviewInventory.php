<?php

namespace App\Actions\Stock;

use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\SaleStatus;
use App\Enums\SupplierReturnStatus;
use App\Models\Accessory;
use App\Models\AfterSale;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\TradeIn;

/**
 * Compare le comptage au stock actuel de la boutique, sans rien écrire.
 *
 * Les ventes restent possibles pendant l'inventaire : ce qui a bougé depuis le comptage est corrigé.
 *
 * - Appareil attendu (en stock, à réparer, prêt à vendre) non lu : « perdu », sauf s'il a un mouvement dans la
 *   boutique depuis l'ouverture (réservé puis abandonné, vente annulée…) : « non vérifié », sans effet.
 * - Appareil perdu de cette boutique, lu : « retrouvé ».
 * - Appareil de cette boutique lu, réservé (même avant l'ouverture) ou vendu pendant l'inventaire (mouvement depuis l'ouverture) : « sorti », sans effet, avec le numéro de la vente.
 * - Remplaçant donné en échange SAV pendant l'inventaire, lu : « sorti » aussi, avec le numéro du SAV.
 * - Appareil renvoyé au fournisseur par cette boutique, lu : « sorti », avec le numéro du retour. Il peut devenir « rendu »
 *   pendant l'inventaire, car un avoir n'écrit aucun mouvement. Non lu : absent des lignes, jamais « perdu ».
 * - Ancien téléphone d'un troc rendu au client par cette boutique, lu : « sorti », avec le numéro du troc.
 * - IMEI lu inconnu, d'une autre boutique, ou vendu sans vente enregistrée : « inconnu », sans effet.
 * - Accessoire de la boutique : compté (0 s'il n'a pas été compté) + mouvements depuis le comptage (`moved`)
 *   contre la quantité en stock. Sans repère (inventaire ouvert avant la mise à jour) : pas de correction.
 *   Compté + vendu depuis < 0 : « à recompter », la validation est refusée jusqu'au recomptage.
 * - Accessoire compté absent de la boutique : nouvelle ligne de stock à la validation.
 */
class ReviewInventory
{
    public const EXPECTED = [DeviceStatus::EnStock, DeviceStatus::AReparer, DeviceStatus::PretAVendre];

    /**
     * @return list<array{item_type: string, item_id: ?int, accessory_id: ?int, label: string, imei: ?string,
     *     expected: int, counted: int, moved: int, difference: int, outcome: string, reason: ?string, unit_cost: int, return_id?: int}>
     */
    public function handle(Inventory $inventory): array
    {
        $lines = [];
        $scans = $inventory->scans()->get()->keyBy('imei');

        $expected = Device::withoutGlobalScope('shop')->with('phoneModel')
            ->where('shop_id', $inventory->shop_id)->whereIn('status', self::EXPECTED)->orderBy('id')->get();

        $movedDevices = $inventory->opened_movement_id === null ? collect() : StockMovement::withoutGlobalScopes()
            ->where('shop_id', $inventory->shop_id)->where('item_type', 'device')->where('id', '>', $inventory->opened_movement_id)
            ->whereIn('item_id', $expected->pluck('id'))->distinct()->pluck('item_id')->flip();

        foreach ($expected as $device) {
            $seen = $scans->has($device->imei);
            $lines[] = $this->deviceLine($device, $seen ? 1 : 0, match (true) {
                $seen => 'ok',
                $movedDevices->has($device->id) => 'non_verifie',
                default => 'perdu',
            });
            $scans->forget($device->imei);
        }

        $found = Device::withoutGlobalScope('shop')->with('phoneModel')
            ->where('shop_id', $inventory->shop_id)->whereIn('status', [DeviceStatus::Perdu, DeviceStatus::Reserve, DeviceStatus::Vendu, DeviceStatus::RetourFournisseur, DeviceStatus::Rendu, DeviceStatus::RenduClient])
            ->whereIn('imei', $scans->keys())->get()->keyBy('imei');

        $movedFound = $this->movedDeviceIds($inventory, $found->where('status', DeviceStatus::Vendu)->pluck('id')->all());
        $sales = $this->salesOf($inventory, $found->filter(fn ($d) => $d->status === DeviceStatus::Reserve || isset($movedFound[$d->id]))->pluck('id')->all());
        $exchanges = $this->exchangesOf($inventory, array_keys($movedFound));
        $returns = $this->returnsOf($inventory, $found->whereIn('status', [DeviceStatus::RetourFournisseur, DeviceStatus::Rendu])->pluck('id')->all());

        $givenBack = TradeIn::withoutGlobalScope('shop')->with(['sale' => fn ($q) => $q->withoutGlobalScope('shop')])
            ->where('shop_id', $inventory->shop_id)->whereNotNull('returned_at')
            ->whereIn('device_id', $found->where('status', DeviceStatus::RenduClient)->pluck('id'))->orderBy('id')->get()->keyBy('device_id');

        foreach ($scans as $imei => $scan) {
            $device = $found[$imei] ?? null;
            // Réservé : sorti quelle que soit la date de la réservation ; vendu : seulement s'il a bougé depuis l'ouverture.
            $sale = $device && ($device->status === DeviceStatus::Reserve || ($device->status === DeviceStatus::Vendu && isset($movedFound[$device->id])))
                ? ($sales[$device->id] ?? null) : null;
            $lines[] = match (true) {
                $device?->status === DeviceStatus::Perdu => $this->deviceLine($device, 1, 'retrouve'),
                // Avant la vente : un remplaçant déjà vendu puis repris garde son ancienne ligne de vente.
                isset($exchanges[$device?->id]) => ['label' => 'Échangé en SAV : '.$exchanges[$device->id]] + $this->deviceLine($device, 1, 'sorti'),
                $sale !== null => ['label' => 'Vendu ou réservé : '.$sale->displayNumber()] + $this->deviceLine($device, 1, 'sorti'),
                isset($returns[$device?->id]) => [
                    'label' => $device->status->label().' : '.$returns[$device->id]->number,
                    'return_id' => $returns[$device->id]->id,
                ] + $this->deviceLine($device, 1, 'sorti'),
                isset($givenBack[$device?->id]) => ['label' => 'Rendu au client : '.$givenBack[$device->id]->sale->displayNumber()] + $this->deviceLine($device, 1, 'sorti'),
                default => ['item_type' => 'imei', 'item_id' => null, 'accessory_id' => null, 'label' => 'IMEI inconnu dans le stock de cette boutique',
                    'imei' => $imei, 'expected' => 0, 'counted' => 1, 'moved' => 0, 'difference' => 1, 'outcome' => 'inconnu', 'reason' => null, 'unit_cost' => 0],
            };
        }

        $counts = $inventory->counts()->get()->keyBy('accessory_id');
        $products = Product::withoutGlobalScope('shop')->with('accessory')->where('shop_id', $inventory->shop_id)->get()
            ->sortBy('accessory.name');

        $reserved = $this->reservedBySales($inventory);

        // Un seul chargement des mouvements utiles (au-delà du plus petit repère), ventilés par ligne de stock.
        $minMark = $counts->pluck('movement_mark')->filter(fn ($m) => $m !== null)->min();
        $movements = $minMark === null ? collect() : StockMovement::withoutGlobalScopes()->where('item_type', 'product')
            ->whereIn('item_id', $products->pluck('id'))->where('id', '>', $minMark)->get(['id', 'item_id', 'quantity'])->groupBy('item_id');

        foreach ($products as $product) {
            $count = $counts->pull($product->accessory_id);
            $counted = $count?->counted_quantity ?? 0;
            $moved = $count?->movement_mark === null ? 0 : (int) ($movements[$product->id] ?? collect())->where('id', '>', $count->movement_mark)->sum('quantity');
            $difference = $counted + $moved - $product->quantity;
            $lines[] = [
                'item_type' => 'product', 'item_id' => $product->id, 'accessory_id' => $product->accessory_id,
                'label' => $product->accessory->name, 'imei' => null,
                'expected' => $product->quantity, 'counted' => $counted, 'moved' => $moved, 'difference' => $difference,
                // Compté + vendu depuis < 0 : le comptage est forcément faux, on ne devine pas le stock.
                'outcome' => match (true) {
                    $counted + $moved < 0 => 'a_recompter',
                    $difference === 0 => 'ok',
                    default => 'ajuste',
                }, 'reason' => $count?->reason, 'unit_cost' => $product->average_cost,
                // Articles déjà sortis du stock par une vente en attente de la boutique : à ne pas compter.
                'reserved' => $reserved[$product->id] ?? [],
            ];
        }

        $names = Accessory::whereIn('id', $counts->keys())->pluck('name', 'id');
        foreach ($counts as $accessoryId => $count) {
            $lines[] = [
                'item_type' => 'accessory', 'item_id' => $accessoryId, 'accessory_id' => $accessoryId,
                'label' => $names[$accessoryId] ?? 'Accessoire', 'imei' => null,
                'expected' => 0, 'counted' => $count->counted_quantity, 'moved' => 0, 'difference' => $count->counted_quantity,
                'outcome' => $count->counted_quantity === 0 ? 'ok' : 'ajuste', 'reason' => $count->reason, 'unit_cost' => 0,
            ];
        }

        return $lines;
    }

    /**
     * Quantités tenues par les ventes ouvertes (en attente, refusée, à encaisser) de la boutique.
     *
     * @return array<int, list<array{number: string, quantity: int}>> par ligne de stock
     */
    private function reservedBySales(Inventory $inventory): array
    {
        $sales = Sale::withoutGlobalScopes()->where('shop_id', $inventory->shop_id)
            ->whereIn('status', [SaleStatus::EnAttente, SaleStatus::Refusee, SaleStatus::AEncaisser])->get()->keyBy('id');
        $reserved = [];
        foreach (SaleItem::where('item_type', 'product')->whereIn('sale_id', $sales->keys())->orderBy('id')->get() as $item) {
            $reserved[$item->item_id][] = ['number' => $sales[$item->sale_id]->displayNumber(), 'quantity' => $item->quantity];
        }

        return $reserved;
    }

    private function deviceLine(Device $device, int $counted, string $outcome): array
    {
        $expected = in_array($outcome, ['retrouve', 'sorti'], true) ? 0 : 1;

        return [
            'item_type' => 'device', 'item_id' => $device->id, 'accessory_id' => null,
            'label' => $device->phoneModel->label(), 'imei' => $device->imei,
            'expected' => $expected, 'counted' => $counted, 'moved' => 0,
            // « Non vérifié » et « sorti » sont sans effet sur le stock : pas d'écart.
            'difference' => in_array($outcome, ['non_verifie', 'sorti'], true) ? 0 : $counted - $expected,
            'outcome' => $outcome, 'reason' => null, 'unit_cost' => $device->costPrice(),
        ];
    }

    /**
     * Appareils de la liste qui ont un mouvement dans la boutique depuis l'ouverture.
     *
     * @param  list<int>  $ids
     * @return array<int, true> indexé par id d'appareil
     */
    private function movedDeviceIds(Inventory $inventory, array $ids): array
    {
        if ($inventory->opened_movement_id === null || $ids === []) {
            return [];
        }

        return StockMovement::withoutGlobalScopes()->where('shop_id', $inventory->shop_id)->where('item_type', 'device')
            ->whereIn('item_id', $ids)->where('id', '>', $inventory->opened_movement_id)->distinct()->pluck('item_id')
            ->mapWithKeys(fn ($id) => [$id => true])->all();
    }

    /**
     * Appareils dont le dernier mouvement depuis l'ouverture est une sortie en échange SAV, même boutique : pas de fuite.
     *
     * @param  list<int>  $deviceIds  appareils vendus qui ont bougé depuis l'ouverture
     * @return array<int, string> numéro du SAV par id d'appareil
     */
    private function exchangesOf(Inventory $inventory, array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }
        $exits = StockMovement::withoutGlobalScopes()->where('shop_id', $inventory->shop_id)->where('item_type', 'device')
            ->whereIn('item_id', $deviceIds)->where('id', '>', $inventory->opened_movement_id)->orderBy('id')->get()
            ->keyBy('item_id')->filter(fn (StockMovement $m) => $m->type === MovementType::Sav && $m->quantity < 0);

        return AfterSale::withoutGlobalScopes()->where('shop_id', $inventory->shop_id)->whereIn('id', $exits->pluck('document_id'))
            ->pluck('number', 'replacement_device_id')->all();
    }

    /**
     * Dernier retour fournisseur, non annulé, de chaque appareil, même boutique : pas de fuite.
     *
     * @param  list<int>  $deviceIds  appareils chez le fournisseur ou rendus
     * @return array<int, SupplierReturn> indexé par id d'appareil
     */
    private function returnsOf(Inventory $inventory, array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }

        return SupplierReturnLine::with('supplierReturn')->where('item_type', 'device')->whereIn('item_id', $deviceIds)
            ->whereHas('supplierReturn', fn ($q) => $q->where('shop_id', $inventory->shop_id)->where('status', '!=', SupplierReturnStatus::Annule))
            ->orderBy('id')->get()->keyBy('item_id')->map->supplierReturn->all();
    }

    /**
     * Dernière vente (en attente ou encaissée) de chaque appareil, même boutique : pas de fuite.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, Sale> indexé par id d'appareil
     */
    private function salesOf(Inventory $inventory, array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }
        $saleIds = SaleItem::where('item_type', 'device')->whereIn('item_id', $deviceIds)->orderBy('id')->pluck('sale_id', 'item_id')->all();
        $sales = Sale::withoutGlobalScopes()->where('shop_id', $inventory->shop_id)->whereIn('id', array_values($saleIds))->get()->keyBy('id');

        return collect($saleIds)->map(fn ($saleId) => $sales[$saleId] ?? null)->filter()->all();
    }
}
