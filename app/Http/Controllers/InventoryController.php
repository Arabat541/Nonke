<?php

namespace App\Http\Controllers;

use App\Actions\Stock\CancelInventory;
use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\RecordInventoryCount;
use App\Actions\Stock\RecordInventoryScan;
use App\Actions\Stock\ReviewInventory;
use App\Actions\Stock\ValidateInventory;
use App\Enums\InventoryStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Shop;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function index(ShopContext $context): View
    {
        return view('inventories.index', [
            'open' => Inventory::with('shop')->where('status', InventoryStatus::Ouvert)->latest('id')->get(),
            'done' => Inventory::with(['shop', 'validator'])->withCount(['lines as gaps_count' => fn ($q) => $q->where('outcome', '!=', 'ok')])
                ->where('status', InventoryStatus::Valide)->latest('validated_at')->paginate(25),
            'needsShop' => $context->isAllShops(),
            'shops' => $context->isAllShops() ? Shop::active()->orderBy('city')->get() : collect(),
        ]);
    }

    public function store(Request $request, ShopContext $context, OpenInventory $action): RedirectResponse
    {
        $shopId = $context->shopId() ?? (int) $request->validate([
            'shop_id' => ['required', 'integer', Rule::exists('shops', 'id')->where('is_active', true)],
        ], [], ['shop_id' => 'boutique'])['shop_id'];

        try {
            $inventory = $action->handle($request->user(), $shopId);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('inventaires.count', $inventory)->with('status', 'Inventaire ouvert : comptez les appareils et les accessoires.');
    }

    public function count(Inventory $inventory): View|RedirectResponse
    {
        if (! $inventory->isOpen()) {
            return redirect()->route('inventaires.show', $inventory);
        }

        $products = Product::withoutGlobalScope('shop')->with('accessory')->where('shop_id', $inventory->shop_id)->get();
        $counts = $inventory->counts()->get()->keyBy('accessory_id');
        $models = Device::withoutGlobalScope('shop')->with('phoneModel')->where('shop_id', $inventory->shop_id)
            ->whereIn('imei', $inventory->scans()->pluck('imei'))->get()->keyBy('imei');

        return view('inventories.count', [
            'inventory' => $inventory->load('shop'),
            'config' => [
                'urls' => [
                    'scan' => route('inventaires.scan', $inventory),
                    'count' => route('inventaires.counts', $inventory),
                ],
                'scans' => $inventory->scans()->orderByDesc('id')->get()
                    ->map(fn ($s) => ['imei' => $s->imei, 'label' => $models->get($s->imei)?->phoneModel->label()])->values(),
                // Comptage à l'aveugle : la quantité en stock n'est jamais envoyée à la page.
                'accessories' => $products->sortBy('accessory.name')->map(fn (Product $p) => [
                    'id' => $p->accessory_id, 'label' => $p->accessory->name,
                    'counted' => $counts->get($p->accessory_id)?->counted_quantity,
                ])->values(),
                'extra' => $counts->except($products->pluck('accessory_id')->all())->map(fn ($c) => [
                    'id' => $c->accessory_id, 'label' => $c->accessory->name, 'counted' => $c->counted_quantity,
                ])->values(),
                'catalog' => Accessory::active()->whereNotIn('id', $products->pluck('accessory_id'))->orderBy('name')->get(['id', 'name'])
                    ->map(fn ($a) => ['id' => $a->id, 'label' => $a->name])->values(),
            ],
        ]);
    }

    public function scan(Request $request, Inventory $inventory, RecordInventoryScan $action): JsonResponse
    {
        $data = $request->validate(['imei' => ['required', 'string', 'max:30']]);

        try {
            $scan = $action->handle($inventory, $data['imei']);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        $device = $scan->device_id ? Device::withoutGlobalScope('shop')->with('phoneModel')->find($scan->device_id) : null;

        return response()->json(['imei' => $scan->imei, 'label' => $device?->phoneModel->label()]);
    }

    public function unscan(Request $request, Inventory $inventory, RecordInventoryScan $action): JsonResponse
    {
        $data = $request->validate(['imei' => ['required', 'string', 'max:30']]);

        try {
            $action->remove($inventory, $data['imei']);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return response()->json(['ok' => true]);
    }

    public function saveCount(Request $request, Inventory $inventory, RecordInventoryCount $action): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'accessory_id' => ['required', 'integer', Rule::exists('accessories', 'id')],
            'counted' => ['required', 'integer', 'min:0', 'max:100000'],
            'reason' => ['nullable', 'string', 'max:255'],
            'recount' => ['nullable', 'boolean'],
        ]);

        try {
            $count = $action->handle($inventory, (int) $data['accessory_id'], (int) $data['counted'], $data['reason'] ?? null, $request->boolean('recount'));
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        // Recomptage depuis l'écran de revue : formulaire classique, retour à la revue.
        if ($request->boolean('recount')) {
            return redirect()->route('inventaires.review', $inventory)->with('status', 'Comptage enregistré.');
        }

        return response()->json(['accessory_id' => $count->accessory_id, 'counted' => $count->counted_quantity]);
    }

    public function review(Request $request, Inventory $inventory, ReviewInventory $review): View|RedirectResponse
    {
        if (! $inventory->isOpen()) {
            return redirect()->route('inventaires.show', $inventory);
        }

        return view('inventories.review', [
            'inventory' => $inventory->load('shop'),
            // Une ligne conforme grâce à la correction des ventes reste affichée : on voit ce qui a bougé.
            'lines' => collect($lines = $review->handle($inventory))->filter(fn ($l) => $l['outcome'] !== 'ok' || $l['moved'] !== 0)->values(),
            'okCount' => collect($lines)->where('outcome', 'ok')->count(),
        ]);
    }

    public function validateInventory(Request $request, Inventory $inventory, ValidateInventory $action, RecordInventoryCount $counts, ReviewInventory $review): RedirectResponse
    {
        $data = $request->validate(['reasons' => ['array'], 'reasons.*' => ['nullable', 'string', 'max:255']]);

        try {
            // Les motifs saisis à la revue sont enregistrés avec le comptage de leur accessoire.
            foreach (collect($review->handle($inventory))->where('outcome', 'ajuste') as $line) {
                if (array_key_exists($line['accessory_id'], $data['reasons'] ?? [])) {
                    $counts->handle($inventory, $line['accessory_id'], $line['counted'], $data['reasons'][$line['accessory_id']]);
                }
            }
            $action->handle($request->user(), $inventory);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('inventaires.show', $inventory)->with('status', 'Inventaire validé : le stock est à jour.');
    }

    public function cancel(Request $request, Inventory $inventory, CancelInventory $action): RedirectResponse
    {
        try {
            $action->handle($request->user(), $inventory);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('inventaires.index')->with('status', 'Inventaire annulé : le stock n\'a pas changé.');
    }

    public function show(Request $request, Inventory $inventory): View|RedirectResponse
    {
        if ($inventory->isOpen()) {
            return redirect()->route('inventaires.count', $inventory);
        }

        return view('inventories.show', [
            'inventory' => $inventory->load(['shop', 'opener', 'validator']),
            'lines' => $inventory->lines()->where(fn ($q) => $q->where('outcome', '!=', 'ok')->orWhere('moved', '!=', 0))->orderBy('id')->get(),
            'okCount' => $inventory->lines()->where('outcome', 'ok')->count(),
            'showCosts' => $request->user()->can('marges.voir'),
        ]);
    }
}
