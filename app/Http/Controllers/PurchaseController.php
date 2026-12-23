<?php

namespace App\Http\Controllers;

use App\Actions\Stock\RecordPurchase;
use App\Actions\Suppliers\CorrectSupplierAccount;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\PurchaseState;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesSupplierWrite;
use App\Http\Requests\PurchaseRequest;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\ShopContext;
use App\Support\SupplierAccess;
use App\Support\SupplierAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PurchaseController extends Controller
{
    use AnnouncesSupplierWrite;

    /** Onglet « Factures fournisseurs » de la boutique consultée. Montants, état et filtre par état : SupplierAccess::seesAmounts. */
    public function index(Request $request, ShopContext $context): View
    {
        $user = $request->user();
        abort_unless(SupplierAccess::seesSuppliers($user), 403);

        $showMoney = SupplierAccess::seesAmounts($user);
        $q = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $state = $showMoney && is_string($request->query('etat')) ? PurchaseState::tryFrom($request->query('etat')) : null;
        $like = '%'.addcslashes($q, '%_\\').'%';

        return view('purchases.index', [
            'purchases' => Purchase::query()->with('shop')
                ->when($showMoney, fn ($query) => $query->withAccount())
                ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('invoice_number', 'like', $like)
                    ->orWhere('supplier', 'like', $like)
                    ->orWhereHas('supplierRecord', fn ($s) => $s->where('name', 'like', $like))))
                ->when($state, fn ($query) => $query->inState($state))
                ->orderByDesc('purchased_on')->orderByDesc('id')->paginate(25)->withQueryString(),
            'q' => $q,
            'state' => $state,
            'showMoney' => $showMoney,
            'showShop' => $context->isAllShops(),
            'counts' => StockController::counts(),
        ]);
    }

    public function create(Request $request, ShopContext $context): View
    {
        $user = $request->user();
        $payFrom = RecordSupplierPayment::places($user);

        return view('purchases.create', [
            'config' => [
                'payFrom' => array_keys($payFrom),
                'userId' => $user->id,
                'canPriceNew' => $user->isPatron(),
                'canPriceUsed' => $user->can('prix.fixer_occasion'),
                'needsShop' => $context->isAllShops(),
                'shopId' => $context->shopId(),
                // Avoirs disponibles par boutique puis fournisseur, pour qui voit les montants seulement.
                'credits' => SupplierAccess::seesAmounts($user) ? (object) SupplierAccount::credits($context->shopId()) : null,
                'suppliers' => Supplier::active()->orderBy('name')->get(['id', 'name', 'payment_terms_days', 'warranty_days'])
                    ->map(fn (Supplier $s) => ['id' => $s->id, 'label' => $s->name, 'terms' => $s->payment_terms_days, 'warranty' => $s->warranty_days])->values(),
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
                    'supplier' => route('fournisseurs.store'),
                    'model' => route('modeles.store'),
                    'accessory' => route('accessoires.store'),
                ],
            ],
            'shops' => $context->isAllShops() ? Shop::active()->orderBy('city')->get() : collect(),
            'canSettle' => $user->can('fournisseurs.payer'),
            'payFrom' => $payFrom,
            'showCredits' => SupplierAccess::seesAmounts($user),
        ]);
    }

    public function store(PurchaseRequest $request, RecordPurchase $action): RedirectResponse
    {
        try {
            $purchase = $action->handle($request->user(), $request->validated());
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        // `purchase_saved` vide le brouillon, au rejeu aussi : gardé après un double appui, il ferait saisir deux fois les mêmes accessoires.
        $redirect = $this->announce(redirect()->route('arrivages.show', $purchase)->with('purchase_saved', true), $request->user(), $purchase, 'Facture enregistrée.');

        if ($warnings = $action->luhnWarnings($purchase)) {
            $redirect->with('warning', 'IMEI à vérifier (clé de contrôle incorrecte) : '.implode(', ', $warnings).'. Corrigez-le sur la fiche appareil si c\'est une erreur de saisie.');
        }

        return $redirect;
    }

    public function show(Request $request, Purchase $purchase): View
    {
        $user = $request->user();
        $movements = $purchase->movements()->with('item')->orderBy('id')->get();
        $showMoney = SupplierAccess::seesAmounts($user);
        $entries = $showMoney
            ? $purchase->ledgerEntries()->with(['document' => fn ($morph) => $morph->morphWith([SupplierPayment::class => ['cashMovement']]), 'user'])->orderBy('id')->get()
            : collect();

        return view('purchases.show', [
            'purchase' => $purchase->load('user', 'shop'),
            'devices' => $movements->filter(fn ($m) => $m->item instanceof Device),
            'products' => $movements->filter(fn ($m) => $m->item instanceof Product),
            'showCosts' => $user->can('marges.voir'),
            'showSupplier' => SupplierAccess::seesSuppliers($user),
            'showMoney' => $showMoney,
            // Sommes des lignes du compte : rien n'est calculé pour qui ne voit pas les montants.
            'account' => $showMoney ? [
                'corrections' => $entries->where('type', SupplierEntryType::Correction)->sum('amount'),
                'paid' => -$entries->whereIn('type', [SupplierEntryType::Paiement, SupplierEntryType::Annulation])->sum('amount'),
                'credit' => -$entries->where('type', SupplierEntryType::ImputationAvoir)->sum('amount'),
                'remaining' => $entries->sum('amount'),
            ] : null,
            // Tout ce qui a changé la dette depuis la facture elle-même.
            'entries' => $entries->where('type', '!=', SupplierEntryType::Achat),
            'canPay' => $showMoney && $this->canPay($user, $purchase),
            'correction' => CorrectSupplierAccount::allowed($user) ? $this->correctionConfig($purchase) : null,
            'places' => array_values(array_filter(CashPlace::cases(), fn (CashPlace $p) => $this->canPay($user, $purchase, $p))),
            'buckets' => CashBucket::cases(),
            'paymentKey' => (string) (old('idempotency_key') ?: Str::uuid()),
        ]);
    }

    public function pay(Request $request, Purchase $purchase, RecordSupplierPayment $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->canPay($user, $purchase), 403);
        $supplier = $purchase->supplierRecord()->firstOrFail();

        $data = $request->validate([
            'place' => ['required', Rule::enum(CashPlace::class)],
            'bucket' => ['required', Rule::enum(CashBucket::class)],
            'amount' => ['required', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['required', 'uuid'],
        ], [], ['place' => 'lieu', 'bucket' => 'moyen', 'amount' => 'montant', 'reference' => 'référence']);

        $place = CashPlace::from($data['place']);
        if (! $this->canPay($user, $purchase, $place)) {
            throw ValidationException::withMessages(['place' => "Vous n'avez pas le droit de sortir de l'argent du coffre."]);
        }

        try {
            $payment = $action->handle(
                $user, $supplier, $purchase->shop_id, SupplierPaymentSource::Caisse, $place, CashBucket::from($data['bucket']),
                $data['amount'], $data['reference'] ?? null, null, null, $purchase, $data['idempotency_key'],
            );
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return $this->announce(redirect()->route('arrivages.show', $purchase), $user, $payment, 'Paiement enregistré.');
    }

    /** Correction de compte. Champs et erreurs sous `correction.*` : la fiche porte aussi le formulaire de paiement. */
    public function correct(Request $request, Purchase $purchase, CorrectSupplierAccount $action): RedirectResponse
    {
        abort_unless(CorrectSupplierAccount::allowed($request->user()), 403);

        $data = $request->validate([
            'correction.amount' => ['required', 'integer', 'not_in:0'],
            'correction.reason' => ['nullable', 'string', 'max:255'],
            'correction.idempotency_key' => ['required', 'uuid'],
        ], ['correction.amount.not_in' => 'Le montant doit être différent de 0.'], ['correction.amount' => 'montant', 'correction.reason' => 'motif'])['correction'];

        try {
            $correction = $action->handle($request->user(), $purchase, $data['amount'], $data['reason'] ?? null, $data['idempotency_key']);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages(collect($e->errors)->mapWithKeys(fn (string $message, string $field) => ["correction.{$field}" => $message])->all());
        }

        return $this->announce(redirect()->route('arrivages.show', $purchase), $request->user(), $correction, 'Correction enregistrée.');
    }

    /**
     * Ce qu'il faut à la page pour montrer le reste dû et l'avoir avant et après la correction.
     *
     * @return array<string, mixed>
     */
    private function correctionConfig(Purchase $purchase): array
    {
        $open = SupplierAccount::openPurchases($purchase->shop_id, $purchase->supplier_id);

        return [
            'due' => $purchase->remaining(),
            'credit' => SupplierAccount::credit($purchase->shop_id, $purchase->supplier_id),
            'othersDue' => (int) $open->where('id', '!=', $purchase->id)->sum('due'),
            'value' => $purchase->total + $purchase->corrections(),
            'amount' => old('correction.amount', ''),
        ];
    }

    /** Paiement depuis la caisse de la boutique de la facture (un lieu précis, ou l'un des deux). */
    private function canPay(User $user, Purchase $purchase, ?CashPlace $place = null): bool
    {
        return RecordSupplierPayment::allowed($user, $purchase->shop_id, SupplierPaymentSource::Caisse, $place);
    }
}
