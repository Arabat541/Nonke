<?php

namespace App\Http\Controllers;

use App\Actions\Cash\PaySupplier;
use App\Actions\Stock\RecordPurchase;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Http\Requests\PurchaseRequest;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Support\ShopContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PurchaseController extends Controller
{
    public function create(Request $request, ShopContext $context): View
    {
        $user = $request->user();

        return view('purchases.create', [
            'config' => [
                'userId' => $user->id,
                'canPriceNew' => $user->isPatron(),
                'canPriceUsed' => $user->can('prix.fixer_occasion'),
                'needsShop' => $context->isAllShops(),
                'models' => PhoneModel::active()->orderBy('brand')->orderBy('name')->get()
                    ->map(fn (PhoneModel $m) => ['id' => $m->id, 'label' => $m->label()])->values(),
                'accessoryCatalog' => Accessory::active()->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Accessory $a) => ['id' => $a->id, 'label' => $a->name])->values(),
                // Après une erreur, le même jeton : rien n'a été écrit avec lui. Le brouillon du navigateur le garde aussi.
                'idempotencyKey' => $request->old('idempotency_key') ?: (string) Str::uuid(),
                'today' => now()->toDateString(),
                'old' => $request->old() ?: null,
                'errors' => (object) ($request->session()->get('errors')?->getBag('default')->toArray() ?? []),
                'urls' => [
                    'suggest' => route('prix-suggere'),
                    'model' => route('modeles.store'),
                    'accessory' => route('accessoires.store'),
                ],
            ],
            'shops' => $context->isAllShops() ? Shop::active()->orderBy('city')->get() : collect(),
        ]);
    }

    public function store(PurchaseRequest $request, RecordPurchase $action): RedirectResponse
    {
        try {
            $purchase = $action->handle($request->user(), $request->validated());
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        $redirect = redirect()->route('arrivages.show', $purchase)->with('status', 'Arrivage enregistré.');

        if ($warnings = $action->luhnWarnings($purchase)) {
            $redirect->with('warning', 'IMEI à vérifier (clé de contrôle incorrecte) : '.implode(', ', $warnings).'. Corrigez-le sur la fiche appareil si c\'est une erreur de saisie.');
        }

        return $redirect;
    }

    public function show(Request $request, Purchase $purchase): View
    {
        $user = $request->user();
        $movements = $purchase->movements()->with('item')->orderBy('id')->get();
        $canPay = PaySupplier::allowed($user, $purchase);

        return view('purchases.show', [
            'purchase' => $purchase->load('user', 'shop'),
            'devices' => $movements->filter(fn ($m) => $m->item instanceof Device),
            'products' => $movements->filter(fn ($m) => $m->item instanceof Product),
            'showCosts' => $user->can('marges.voir'),
            // Le total et les paiements : pour qui a saisi les coûts ou voit les marges.
            'showMoney' => $canPay || $user->can('marges.voir'),
            'total' => $purchase->total,
            'paid' => $purchase->paid(),
            'remaining' => $purchase->remaining(),
            'payments' => $purchase->cashMovements()->withoutGlobalScopes()->where('type', 'fournisseur')->with('user')->orderBy('id')->get(),
            'canPay' => $canPay,
            'places' => array_values(array_filter(CashPlace::cases(), fn (CashPlace $p) => PaySupplier::allowed($user, $purchase, $p))),
            'buckets' => CashBucket::cases(),
            'paymentKey' => (string) (old('idempotency_key') ?: Str::uuid()),
        ]);
    }

    public function pay(Request $request, Purchase $purchase, PaySupplier $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless(PaySupplier::allowed($user, $purchase), 403);

        $data = $request->validate([
            'place' => ['required', Rule::enum(CashPlace::class)],
            'bucket' => ['required', Rule::enum(CashBucket::class)],
            'amount' => ['required', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['required', 'uuid'],
        ], [], ['place' => 'lieu', 'bucket' => 'moyen', 'amount' => 'montant', 'reference' => 'référence']);

        $place = CashPlace::from($data['place']);
        if (! PaySupplier::allowed($user, $purchase, $place)) {
            throw ValidationException::withMessages(['place' => "Vous n'avez pas le droit de sortir de l'argent du coffre."]);
        }

        try {
            $action->handle($user, $purchase, $place, CashBucket::from($data['bucket']), $data['amount'], $data['reference'] ?? null, $data['idempotency_key']);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('arrivages.show', $purchase)->with('status', 'Paiement enregistré.');
    }
}
