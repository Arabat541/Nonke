<?php

namespace App\Http\Controllers;

use App\Actions\Credits\ChangeCreditTerms;
use App\Actions\Credits\RecordCredit;
use App\Enums\CreditRhythm;
use App\Enums\CreditState;
use App\Enums\IdentityType;
use App\Enums\InventoryStatus;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesReplay;
use App\Http\Requests\CreditRequest;
use App\Models\Activity;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\Inventory;
use App\Support\CreditSchedule;
use App\Support\Phone;
use App\Support\Settings;
use App\Support\ShopContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Crédits : préparation, modification avant signature, liste et fiche. Les suites sont dans CreditWorkflowController. */
class CreditController extends Controller
{
    use AnnouncesReplay;

    private const TABS = ['retard' => 'En retard', 'semaine' => 'Cette semaine', 'cours' => 'En cours', 'signer' => 'À signer', 'soldes' => 'Soldés'];

    public function index(Request $request, ShopContext $context): View
    {
        $tab = array_key_exists((string) $request->query('onglet'), self::TABS) ? $request->query('onglet') : 'retard';
        $q = trim((string) $request->query('q'));
        $unpaid = fn ($query) => $query->whereColumn('paid_amount', '<', 'amount');

        $plans = CreditPlan::query()
            ->with(['sale', 'customer', 'device.phoneModel', 'shop', 'installments.allocations'])
            ->withMin(['installments as next_due' => $unpaid], 'due_on')
            // Une recherche porte sur tous les crédits, arrêtés compris.
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $this->matching($w, $q))->latest('id'))
            ->when($q === '', fn ($query) => match ($tab) {
                'retard' => $query->late()->orderBy('next_due')->orderBy('id'),
                'semaine' => $query->where('state', CreditState::EnCours)
                    ->whereHas('installments', fn ($i) => $unpaid($i)->whereBetween('due_on', [today()->toDateString(), today()->addDays(6)->toDateString()]))
                    ->orderBy('next_due')->orderBy('id'),
                'cours' => $query->where('state', CreditState::EnCours)->latest('id'),
                'signer' => $query->where('state', CreditState::EnPreparation)->latest('id'),
                default => $query->where('state', CreditState::Solde)->latest('settled_at'),
            })
            ->paginate(25)->withQueryString();

        return view('credits.index', [
            'plans' => $plans, 'tab' => $tab, 'tabs' => self::TABS, 'q' => $q, 'showShop' => $context->shopId() === null,
        ]);
    }

    public function create(Request $request, ShopContext $context): View
    {
        $user = $request->user();
        $shopId = $context->shopId();

        return view('credits.create', [
            'needsShop' => $shopId === null,
            'isPatron' => $user->isPatron(),
            'identityTypes' => IdentityType::cases(),
            'inventoryOpen' => $shopId !== null && Inventory::where('shop_id', $shopId)->where('status', InventoryStatus::Ouvert)->exists(),
            'config' => $shopId === null ? [] : $this->termsConfig($request) + [
                'shopId' => $shopId,
                'idempotencyKey' => (string) Str::uuid(),
                'lookupUrl' => route('ventes.lookup'),
                'customerSearchUrl' => route('clients.search'),
                'customerStoreUrl' => route('clients.store'),
                // « 0 » est remplacé par le client choisi.
                'customerStatusUrl' => route('clients.credit', 0),
                'identityStoreUrl' => route('clients.pieces.store', 0),
                'csrf' => csrf_token(),
            ],
        ]);
    }

    public function store(CreditRequest $request, ShopContext $context, RecordCredit $action): RedirectResponse
    {
        $shopId = $context->shopId();
        if ($shopId === null) {
            throw ValidationException::withMessages(['shop' => 'Choisissez la boutique où se fait le crédit.']);
        }
        $data = $request->validated();

        // Adresse saisie ici pour une fiche qui n'en avait pas : une adresse déjà connue se change sur la fiche client.
        $customer = Customer::active()->find($data['customer_id'] ?? null);
        if ($customer && trim((string) $customer->address) === '' && ! empty($data['address'])) {
            $customer->update(['address' => $data['address']]);
        }

        try {
            $plan = $action->handle($request->user(), ['shop_id' => $shopId] + $data);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        // `credit_saved_shop` vide le brouillon du navigateur, au rejeu aussi : gardé, il ferait saisir le crédit deux fois.
        return $this->announceOnce(
            $plan, $plan->shop_id, route('credits.show', $plan), route('credits.index'),
            $plan->awaitsSignature() ? 'Crédit préparé : imprimez le contrat et faites-le signer.' : 'Crédit envoyé pour accord : le téléphone est mis de côté.',
            'crédit '.($plan->number ?? "n° {$plan->id}").' préparé',
        )->with('credit_saved_shop', $plan->shop_id);
    }

    public function show(Request $request, CreditPlan $creditPlan): View
    {
        $creditPlan->load([
            'sale.seller', 'sale.items', 'sale.validator', 'customer', 'device.phoneModel', 'identity', 'shop', 'patronApprover',
            'installments.allocations', 'creditPayments.user', 'creditPayments.payments', 'creditPayments.cancellation',
        ]);

        return view('credits.show', [
            'plan' => $creditPlan,
            'sale' => $creditPlan->sale,
            'late' => $creditPlan->customer->lateFlags($request->user()->isPatron() ? null : $creditPlan->shop_id),
            'history' => Activity::where(fn ($query) => $query
                ->where(fn ($w) => $w->where('subject_type', $creditPlan->getMorphClass())->where('subject_id', $creditPlan->id))
                ->orWhere(fn ($w) => $w->where('subject_type', $creditPlan->sale->getMorphClass())->where('subject_id', $creditPlan->sale_id)))
                ->with('causer')->oldest('id')->get(),
        ]);
    }

    public function edit(Request $request, CreditPlan $creditPlan): View
    {
        abort_unless(ChangeCreditTerms::allowed($request->user(), $creditPlan), 403);
        $sale = $creditPlan->sale;

        return view('credits.edit', [
            'plan' => $creditPlan->load(['customer', 'device.phoneModel', 'sale.items']),
            'config' => $this->termsConfig($request) + [
                'subtotal' => $sale->subtotal,
                'terms' => [
                    'discount' => (string) old('discount', $sale->discount),
                    'warranty' => (string) old('warranty_days', $sale->warranty_days),
                    'deposit' => (string) old('deposit', $creditPlan->deposit),
                    'rhythm' => old('rhythm', $creditPlan->rhythm->value),
                    'amount' => (string) old('installment_amount', $creditPlan->installment_amount),
                    'reference_name' => old('reference_name', $creditPlan->reference_name),
                    'reference_phone' => old('reference_phone', Phone::format($creditPlan->reference_phone)),
                    'reference_link' => old('reference_link', $creditPlan->reference_link),
                ],
            ],
        ]);
    }

    public function update(CreditRequest $request, CreditPlan $creditPlan, ChangeCreditTerms $action): RedirectResponse
    {
        abort_unless(ChangeCreditTerms::allowed($request->user(), $creditPlan), 403);

        try {
            $plan = $action->handle($request->user(), $creditPlan, $request->validated());
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('credits.show', $plan)
            ->with('status', $plan->awaitsSignature() ? 'Crédit modifié : imprimez le nouveau contrat, l\'ancien ne vaut plus.' : 'Crédit modifié : il attend un accord.');
    }

    /** Ce que le bloc « échéancier » du navigateur doit savoir ; l'action refait tous les contrôles. */
    private function termsConfig(Request $request): array
    {
        $user = $request->user();
        $settings = app(Settings::class);
        $months = (int) $settings->get('credit_duree_max_mois');
        $withdrawal = (int) $settings->get('credit_retractation_jours');

        return [
            'minPct' => (int) $settings->get('credit_acompte_min_pct'),
            'capPct' => (int) $settings->get('remise_plafond_pct'),
            'canDiscount' => $user->can('remises.accorder'),
            'canValidate' => $user->can('remises.valider'),
            // Dates possibles par rythme pour un contrat d'aujourd'hui.
            'dates' => collect(CreditRhythm::cases())->mapWithKeys(fn (CreditRhythm $rhythm) => [$rhythm->value => array_map(
                fn (CarbonImmutable $date) => $date->format('d/m/Y'), CreditSchedule::dates(today()->toImmutable(), $rhythm, $months, $withdrawal))]),
            'units' => collect(CreditRhythm::cases())->mapWithKeys(fn (CreditRhythm $rhythm) => [$rhythm->value => $rhythm->unit()]),
            'errors' => (object) ($request->session()->get('errors')?->getBag('default')->toArray() ?? []),
        ];
    }

    private function matching($query, string $q): void
    {
        $like = '%'.addcslashes($q, '%_\\').'%';
        $digits = preg_replace('/\D/', '', $q);

        $query->where('number', 'like', $like)
            ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)
                ->when(strlen($digits) >= 4, fn ($w) => $w->orWhere('phone', 'like', "%{$digits}%")))
            ->when(strlen($digits) >= 4, fn ($w) => $w->orWhereHas('device', fn ($d) => $d->withoutGlobalScope('shop')->where('imei', 'like', "%{$digits}%")));
    }
}
