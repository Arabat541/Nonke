<?php

namespace App\Http\Controllers;

use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\Sales\RecordSale;
use App\Enums\DeviceStatus;
use App\Enums\InventoryStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesReplay;
use App\Http\Requests\SaleRequest;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Sale;
use App\Support\Imei;
use App\Support\Settings;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SaleController extends Controller
{
    use AnnouncesReplay;

    private const TABS = ['jour' => "Aujourd'hui", 'attente' => 'En attente', 'toutes' => 'Toutes'];

    public function create(Request $request, ShopContext $context, Settings $settings): View
    {
        $user = $request->user();
        $shopId = $context->shopId();

        return view('sales.create', [
            'needsShop' => $shopId === null,
            'inventoryOpen' => $shopId !== null && Inventory::where('shop_id', $shopId)->where('status', InventoryStatus::Ouvert)->exists(),
            'config' => $shopId === null ? [] : [
                'shopId' => $shopId,
                'idempotencyKey' => (string) Str::uuid(),
                'capPct' => (int) $settings->get('remise_plafond_pct'),
                'canDiscount' => $user->can('remises.accorder'),
                'canValidate' => $user->can('remises.valider'),
                'lookupUrl' => route('ventes.lookup'),
                'customerSearchUrl' => route('clients.search'),
                'customerStoreUrl' => route('clients.store'),
                'csrf' => csrf_token(),
                'errors' => (object) ($request->session()->get('errors')?->getBag('default')->toArray() ?? []),
            ],
        ]);
    }

    public function store(SaleRequest $request, ShopContext $context, RecordSale $action): RedirectResponse
    {
        $shopId = $context->shopId();
        if ($shopId === null) {
            throw ValidationException::withMessages(['shop' => 'Choisissez la boutique où se fait la vente.']);
        }

        $data = $request->validated();
        $data['shop_id'] = $shopId;
        $data['imeis'] = array_values(array_filter($data['imeis'] ?? [], fn ($imei) => trim((string) $imei) !== ''));
        $data['accessories'] = $data['accessories'] ?? [];
        $data['payments'] = $data['payments'] ?? [];
        $data['warranty_days'] = (int) ($data['warranty_days'] ?? 0);

        try {
            $sale = $action->handle($request->user(), $data);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        // `sale_saved_shop` vide le panier du navigateur, au rejeu aussi : gardé, il ferait saisir la vente deux fois.
        return $this->announceOnce(
            $sale, $sale->shop_id, route('ventes.show', $sale), route('ventes.index'),
            $sale->status === SaleStatus::Payee ? 'Vente enregistrée.' : 'Vente envoyée pour validation.',
            $sale->number !== null ? "vente {$sale->number} enregistrée" : "vente en attente n° {$sale->id} envoyée pour validation",
        )->with('sale_saved_shop', $sale->shop_id);
    }

    /** Recherche d'articles vendables de la boutique : jamais de coût. */
    public function lookup(Request $request, ShopContext $context): JsonResponse
    {
        $shopId = $context->shopId();
        $q = trim((string) $request->query('q'));
        if ($shopId === null || mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $digits = Imei::normalize($q);
        $exactImei = strlen($digits) === 15 && ctype_digit($digits);
        $like = '%'.addcslashes($q, '%_\\').'%';

        $devices = Device::with('phoneModel')
            ->where('shop_id', $shopId)
            ->whereIn('status', DeviceStatus::sellable())
            ->whereNotNull('sale_price')
            ->when($exactImei, fn ($query) => $query->where('imei', $digits))
            ->when(! $exactImei, fn ($query) => $query->where(fn ($w) => $w
                ->whereHas('phoneModel', fn ($m) => $m->where('name', 'like', $like)->orWhere('brand', 'like', $like))
                ->when($digits !== '' && strlen($digits) >= 4, fn ($w) => $w->orWhere('imei', 'like', '%'.$digits.'%'))))
            ->orderBy('id')->limit(15)->get()
            ->map(fn (Device $d) => [
                'type' => 'device',
                'id' => $d->id,
                'label' => trim($d->phoneModel->label().' '.$d->storage),
                'imei' => $d->imei,
                'sale_price' => $d->sale_price,
                'quantity' => null,
            ]);

        $products = $exactImei ? collect() : Product::with('accessory')
            ->where('shop_id', $shopId)
            ->where('quantity', '>', 0)->whereNotNull('sale_price')
            ->whereHas('accessory', fn ($a) => $a->where('name', 'like', $like))
            ->orderBy('id')->limit(15)->get()
            ->map(fn (Product $p) => [
                'type' => 'product',
                'id' => $p->id,
                'label' => $p->accessory->name,
                'imei' => null,
                'sale_price' => $p->sale_price,
                'quantity' => $p->quantity,
            ]);

        return response()->json($devices->concat($products)->values());
    }

    public function index(Request $request, ShopContext $context): View
    {
        $tab = array_key_exists((string) $request->query('onglet'), self::TABS) ? $request->query('onglet') : 'jour';
        $filters = $request->validate([
            'type' => ['nullable', 'in:vente,troc,credit'],
            'statut' => ['nullable', 'string', 'in:'.implode(',', array_column(SaleStatus::cases(), 'value'))],
            'du' => ['nullable', 'date'],
            'au' => ['nullable', 'date'],
        ]);

        if (! empty($filters['du']) && ! empty($filters['au']) && Carbon::parse($filters['du'])->gt(Carbon::parse($filters['au']))) {
            [$filters['du'], $filters['au']] = [$filters['au'], $filters['du']];
        }

        $sales = Sale::query()
            ->with(['customer', 'seller', 'shop', 'tradeIn', 'creditPlan.installments'])->withCount('items')
            ->when($filters['type'] ?? null, fn ($q, $type) => match ($type) {
                'troc' => $q->has('tradeIn'),
                'credit' => $q->has('creditPlan'),
                default => $q->doesntHave('tradeIn')->doesntHave('creditPlan'),
            })
            ->when($tab === 'jour', fn ($q) => $q->where('status', SaleStatus::Payee)->whereBetween('paid_at', [now()->startOfDay(), now()->endOfDay()]))
            ->when($tab === 'attente', fn ($q) => $q->whereIn('status', [SaleStatus::EnAttente, SaleStatus::Refusee, SaleStatus::AEncaisser]))
            ->when($tab === 'toutes' && ! empty($filters['statut']), fn ($q) => $q->where('status', $filters['statut']))
            ->when($tab === 'toutes' && ! empty($filters['du']), fn ($q) => $q->where('created_at', '>=', Carbon::parse($filters['du'])->startOfDay()))
            ->when($tab === 'toutes' && ! empty($filters['au']), fn ($q) => $q->where('created_at', '<=', Carbon::parse($filters['au'])->endOfDay()))
            ->latest('id')
            ->paginate(25)->withQueryString();

        return view('sales.index', [
            'sales' => $sales, 'tab' => $tab, 'tabs' => self::TABS, 'filters' => $filters,
            'showShop' => $context->shopId() === null,
        ]);
    }

    public function show(Request $request, Sale $sale): View
    {
        $sale->load(['customer', 'seller', 'discountAuthor', 'validator', 'items.afterSale', 'payments.user', 'tradeIn.checks', 'tradeIn.declaredTo', 'creditPlan.installments']);

        $deviceIds = $sale->items->where('item_type', 'device')->pluck('item_id');
        $visibleDevices = Device::whereIn('id', $deviceIds)->pluck('id')->all();
        $afterSales = $sale->afterSales()->with(['device', 'sale.tradeIn'])->latest('id')->get();

        return view('sales.show', [
            'sale' => $sale,
            'afterSales' => $afterSales,
            'openableDevices' => $this->openableDevices($request, $sale, $afterSales),
            'canSeeCosts' => $request->user()->can('marges.voir'),
            'visibleDevices' => $visibleDevices,
            // Ancien téléphone encore en boutique : condition pour annuler un troc payé et rendre l'argent.
            'returnable' => $sale->tradeIn?->returnableDevice(),
            'tradedVisible' => $sale->tradeIn?->device_id !== null && Device::whereKey($sale->tradeIn->device_id)->exists(),
            'history' => Activity::where('subject_type', $sale->getMorphClass())->where('subject_id', $sale->id)
                ->with('causer')->oldest('id')->get(),
        ]);
    }

    /**
     * Appareils de la vente pour lesquels proposer « Ouvrir un SAV » : vente payée et sous garantie, ligne non
     * rendue, appareil encore vendu, sans SAV en cours. Sans garantie, seulement pour un troc qu'on ne peut plus annuler. L'action refait tous les contrôles.
     *
     * @return array<int, string> id de l'appareil => IMEI
     */
    private function openableDevices(Request $request, Sale $sale, $afterSales): array
    {
        $warrantyEnd = $sale->warrantyEndsAt();
        $covered = $warrantyEnd !== null && ! now()->startOfDay()->gt($warrantyEnd->copy()->startOfDay());
        if ($sale->status !== SaleStatus::Payee || (! $covered && ! OpenAfterSale::warrantyWaived($request->user(), $sale))
            || ! OpenAfterSale::allowed($request->user(), $sale)) {
            return [];
        }

        $busy = $afterSales->filter(fn ($a) => $a->status->isActive())->pluck('device_id')->all();
        $ids = $sale->items->where('item_type', 'device')->whereNull('returned_at')->pluck('item_id')->diff($busy);

        return Device::withoutGlobalScope('shop')->whereIn('id', $ids)->where('status', DeviceStatus::Vendu)->pluck('imei', 'id')->all();
    }
}
