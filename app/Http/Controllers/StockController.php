<?php

namespace App\Http\Controllers;

use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Support\Imei;
use App\Support\ShopContext;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StockController extends Controller
{
    private const NOT_IN_STOCK = [
        DeviceStatus::Vendu, DeviceStatus::Reserve, DeviceStatus::Perdu, DeviceStatus::RetourFournisseur, DeviceStatus::Rendu, DeviceStatus::RenduClient,
    ];

    public function devices(Request $request, ShopContext $context): View
    {
        $status = DeviceStatus::tryFrom((string) $request->query('statut'));
        $condition = DeviceCondition::tryFrom((string) $request->query('etat'));
        $imei = Imei::normalize((string) $request->query('imei'));
        $modelId = (int) $request->query('modele') ?: null;
        $withoutPrice = $request->boolean('sans_prix');

        $devices = Device::query()
            ->with(['phoneModel', 'shop'])
            // Sans filtre de statut, les appareils vendus, réservés, perdus, chez le fournisseur ou rendus ne sont pas listés : ils ne sont plus en stock.
            ->when($status, fn ($q) => $q->where('status', $status), fn ($q) => $q->whereNotIn('status', self::NOT_IN_STOCK))
            ->when($condition, fn ($q) => $q->where('condition', $condition))
            ->when($imei !== '', fn ($q) => $q->where('imei', 'like', "%{$imei}%"))
            ->when($modelId, fn ($q) => $q->where('phone_model_id', $modelId))
            ->when($withoutPrice, fn ($q) => $q->whereNull('sale_price'))
            ->latest('id')
            ->paginate(25)->withQueryString();

        $user = $request->user();

        return view('stock.devices', [
            'devices' => $devices,
            'models' => PhoneModel::orderBy('brand')->orderBy('name')->get(),
            'filters' => [
                'statut' => $status?->value, 'etat' => $condition?->value, 'imei' => $request->query('imei'),
                'modele' => $modelId, 'sans_prix' => $withoutPrice,
            ],
            'showCosts' => $user->can('marges.voir'),
            'showShop' => $context->isAllShops(),
            'newWithoutPrice' => $user->isPatron()
                ? Device::where('condition', DeviceCondition::Neuf)->whereNull('sale_price')
                    ->whereIn('status', DeviceStatus::sellable())->count()
                : 0,
            'counts' => self::counts(),
        ]);
    }

    public function accessories(Request $request, ShopContext $context): View
    {
        $search = trim((string) $request->query('q'));
        $belowThreshold = $request->boolean('sous_seuil');

        $products = Product::query()
            ->with(['accessory', 'shop'])
            ->join('accessories', 'accessories.id', '=', 'products.accessory_id')
            ->select('products.*')
            ->when($search !== '', fn ($q) => $q->where('accessories.name', 'like', "%{$search}%"))
            ->when($belowThreshold, fn ($q) => $q->where('products.alert_threshold', '>', 0)
                ->whereColumn('products.quantity', '<=', 'products.alert_threshold'))
            ->orderBy('accessories.name')
            ->paginate(25)->withQueryString();

        return view('stock.accessories', [
            'products' => $products,
            'filters' => ['q' => $search, 'sous_seuil' => $belowThreshold],
            'showCosts' => $request->user()->can('marges.voir'),
            'showShop' => $context->isAllShops(),
            'counts' => self::counts(),
        ]);
    }

    /**
     * Compteurs des onglets : appareils en stock (hors NOT_IN_STOCK) et accessoires sous le seuil.
     *
     * @return array{devices: int, below: int}
     */
    public static function counts(): array
    {
        return [
            'devices' => Device::whereNotIn('status', self::NOT_IN_STOCK)->count(),
            'below' => Product::where('alert_threshold', '>', 0)->whereColumn('quantity', '<=', 'alert_threshold')->count(),
        ];
    }
}
