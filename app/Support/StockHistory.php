<?php

namespace App\Support;

use App\Enums\MovementType;
use App\Models\Activity;
use App\Models\AfterSale;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\SupplierReturn;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Historique lisible d'un article : mouvements de stock et lignes du journal (prix, corrections),
 * du plus récent au plus ancien. Les coûts n'apparaissent qu'à qui peut voir les marges.
 */
class StockHistory
{
    private const COST_FIELDS = ['acquisition_cost', 'average_cost', 'repair_cost'];

    /**
     * @return Collection<int, array{at: CarbonInterface, label: string, detail: ?string, user: ?string, url: ?string}>
     */
    public static function forDevice(Device $device, User $viewer): Collection
    {
        return self::build($device, $viewer);
    }

    /**
     * @return Collection<int, array{at: CarbonInterface, label: string, detail: ?string, user: ?string, url: ?string}>
     */
    public static function forProduct(Product $product, User $viewer): Collection
    {
        return self::build($product, $viewer);
    }

    private static function build(Model $item, User $viewer): Collection
    {
        $showCosts = $viewer->can('marges.voir');
        // Liens seulement vers les pages que le lecteur peut ouvrir.
        $linkTransfers = $viewer->can('transferts.valider');
        $linkInventories = $viewer->can('inventaires.faire');
        $linkSales = $viewer->can('ventes.vendre');
        $linkReturns = $viewer->can('fournisseurs.retourner');

        $movements = StockMovement::query()
            ->where('item_type', $item->getMorphClass())->where('item_id', $item->getKey())
            ->with(['document' => fn ($morph) => $morph->morphWith([StockTransfer::class => ['fromShop', 'toShop']])], 'user')->get()
            ->map(function (StockMovement $m) use ($showCosts, $item, $linkTransfers, $linkInventories, $linkSales, $linkReturns) {
                $parts = [];
                if ($m->document instanceof Purchase) {
                    $parts[] = $m->document->supplier.($m->document->invoice_number ? ' · facture '.$m->document->invoice_number : '');
                }
                if ($m->document instanceof StockTransfer) {
                    $parts[] = match ($m->type) {
                        MovementType::TransfertSortie => 'vers '.$m->document->toShop->displayName(),
                        MovementType::TransfertEntree => 'de '.$m->document->fromShop->displayName(),
                        default => 'transfert',
                    }.' · '.$m->document->number;
                }
                if ($m->document instanceof Sale) {
                    $parts[] = $m->document->displayNumber();
                }
                if ($m->document instanceof Inventory && ! str_starts_with((string) $m->reason, 'Inventaire du')) {
                    $parts[] = 'Inventaire du '.($m->document->validated_at ?? $m->created_at)->format('d/m/Y');
                }
                if ($m->document instanceof SupplierReturn && $linkReturns) {
                    $parts[] = $m->document->number;
                }
                if ($m->reason) {
                    $parts[] = $m->reason;
                }
                if ($item instanceof Product) {
                    $parts[] = ($m->quantity > 0 ? '+' : '').$m->quantity.' pièce'.(abs($m->quantity) > 1 ? 's' : '');
                }
                if ($showCosts && $m->unit_cost > 0) {
                    $parts[] = match (true) {
                        $item instanceof Product => 'coût unitaire ',
                        $m->type === MovementType::Troc => 'prix de reprise ',
                        $m->type === MovementType::TrocRendu => 'prix de revient ',
                        default => 'prix d\'achat ',
                    }.fcfa($m->unit_cost);
                }

                return [
                    'at' => $m->created_at,
                    'label' => $m->type->label(),
                    'detail' => implode(' · ', $parts) ?: null,
                    'user' => $m->user?->name,
                    'url' => match (true) {
                        $m->document instanceof Purchase => route('arrivages.show', $m->document),
                        $m->document instanceof StockTransfer && $linkTransfers => route('transferts.show', $m->document),
                        $m->document instanceof Sale && $linkSales => route('ventes.show', $m->document),
                        $m->document instanceof AfterSale && $linkSales => route('sav.show', $m->document),
                        $m->document instanceof SupplierReturn && $linkReturns => route('retours-fournisseur.show', $m->document),
                        $m->document instanceof Inventory && $linkInventories => route('inventaires.show', $m->document),
                        default => null,
                    },
                    'order' => $m->id,
                ];
            });

        $activities = Activity::query()
            ->where('subject_type', $item->getMorphClass())->where('subject_id', $item->getKey())
            ->with('causer')->get()
            ->map(function (Activity $a) use ($showCosts) {
                $properties = $a->properties->toArray();
                if (! $showCosts) {
                    foreach (['old', 'attributes'] as $key) {
                        $properties[$key] = array_diff_key($properties[$key] ?? [], array_flip(self::COST_FIELDS));
                    }
                }
                $changes = ActivityPresenter::changes($a->log_name, $properties);

                return [
                    'at' => $a->created_at,
                    'label' => $a->log_name === 'prix' ? 'Prix modifié' : $a->description,
                    'detail' => collect($changes)->map(fn ($c) => $c['label'].' : '.($c['old'] !== '' ? $c['old'] : '—').' → '.$c['new'])->implode(' · ') ?: null,
                    'user' => $a->causer?->name,
                    'url' => null,
                    'order' => 0,
                ];
            });

        return $movements->concat($activities)
            ->sortByDesc(fn ($e) => [$e['at']->getTimestamp(), $e['order']])
            ->values();
    }
}
