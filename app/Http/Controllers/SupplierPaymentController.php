<?php

namespace App\Http\Controllers;

use App\Actions\Suppliers\CancelSupplierPayment;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Actions\Suppliers\RefundSupplierCredit;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesSupplierWrite;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Support\ShopContext;
use App\Support\SupplierAccess;
use App\Support\SupplierAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Paiement d'un fournisseur, avoir remboursé, fiche d'un paiement et son annulation. Payer ou être remboursé engage la
 * caisse d'une seule boutique : le patron la choisit dans le formulaire, un gérant n'a que la sienne.
 */
class SupplierPaymentController extends Controller
{
    use AnnouncesSupplierWrite;

    public function create(Request $request, Supplier $supplier, ShopContext $context): View
    {
        return view('suppliers.pay', $this->form($request, $supplier, $context, 'due'));
    }

    public function store(Request $request, Supplier $supplier, ShopContext $context, RecordSupplierPayment $action): RedirectResponse
    {
        $data = $this->validated($request, $context);

        $purchase = null;
        if ($data['purchase_id'] !== null) {
            $purchase = Purchase::withoutGlobalScope('shop')->where('shop_id', $data['shop_id'])->where('supplier_id', $supplier->id)->find($data['purchase_id'])
                ?? throw ValidationException::withMessages(['purchase_id' => "Cette facture n'appartient pas à ce compte fournisseur."]);
        }

        $payment = $this->run(fn () => $action->handle(
            $request->user(), $supplier, $data['shop_id'], $data['source'], $data['place'], $data['bucket'], $data['amount'],
            $data['reference'], $data['paid_on'], $data['note'], $purchase, $data['idempotency_key'],
        ));

        return $this->announce(redirect()->route('fournisseurs.show', $supplier), $request->user(), $payment, 'Paiement enregistré.');
    }

    public function createRefund(Request $request, Supplier $supplier, ShopContext $context): View
    {
        return view('suppliers.refund', $this->form($request, $supplier, $context, 'credit'));
    }

    public function storeRefund(Request $request, Supplier $supplier, ShopContext $context, RefundSupplierCredit $action): RedirectResponse
    {
        $data = $this->validated($request, $context);

        $refund = $this->run(fn () => $action->handle(
            $request->user(), $supplier, $data['shop_id'], $data['source'], $data['place'], $data['bucket'], $data['amount'],
            $data['reference'], $data['paid_on'], $data['note'], $data['idempotency_key'],
        ));

        return $this->announce(redirect()->route('fournisseurs.show', $supplier), $request->user(), $refund, 'Remboursement enregistré.');
    }

    public function show(Request $request, SupplierPayment $payment): View
    {
        abort_unless(SupplierAccess::seesAmounts($request->user()), 403);

        return view('supplier-payments.show', [
            'payment' => $payment->load(['supplier', 'shop', 'user', 'cashMovement', 'cancellation', 'cancelled']),
            // Une ligne par facture réglée ; aucune facture pour un avoir remboursé.
            'entries' => $payment->ledgerEntries()->whereNotNull('purchase_id')->with('purchase')->orderBy('id')->get(),
            'canCancel' => CancelSupplierPayment::allowed($request->user(), $payment),
        ]);
    }

    public function cancel(Request $request, SupplierPayment $payment, CancelSupplierPayment $action): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
            'place' => ['nullable', Rule::enum(CashPlace::class)],
        ], [], ['reason' => 'motif', 'place' => 'lieu']);

        $this->run(fn () => $action->handle($request->user(), $payment, $data['reason'] ?? null, CashPlace::tryFrom($data['place'] ?? '')));

        return redirect()->route('paiements-fournisseur.show', $payment)->with('status', 'Annulation enregistrée.');
    }

    /**
     * Données des écrans « payer » ($column = due) et « avoir remboursé » (credit) : les comptes de la boutique
     * consultée, ou de toutes pour le patron, où il y a quelque chose à payer ou à recevoir.
     *
     * @return array<string, mixed>
     */
    private function form(Request $request, Supplier $supplier, ShopContext $context, string $column): array
    {
        $accounts = SupplierAccount::totalsBy('shop_id', $context->shopId())
            ->where('e.supplier_id', $supplier->id)->having($column, '>', 0)->orderBy('e.shop_id')->with('shop')->get()
            ->map(fn ($account) => [
                'id' => $account->shop_id,
                'name' => $account->shop->displayName(),
                'amount' => (int) $account->{$column},
                'purchases' => $column === 'credit' ? [] : SupplierAccount::openPurchases($account->shop_id, $supplier->id)
                    ->map(fn (Purchase $p) => ['id' => $p->id, 'label' => $p->displayNumber(), 'due' => $p->due, 'due_on' => $p->due_on?->format('d/m/Y')])
                    ->values()->all(),
            ])->all();

        // Premier affichage : boutique et facture du lien suivi, ou la seule boutique possible. Après un refus : celles
        // saisies, jamais d'autres, sinon un second appui paierait une autre boutique ou une autre facture.
        $retry = $request->session()->hasOldInput();
        $shop = collect($accounts)->firstWhere('id', $retry ? (int) old('shop_id') : $request->integer('boutique'))
            ?? (! $retry && count($accounts) === 1 ? $accounts[0] : null);
        $purchase = collect($shop['purchases'] ?? [])->firstWhere('id', $retry ? (int) old('purchase_id') : $request->integer('facture'));

        $gone = match (true) {
            ! $retry => null,
            old('shop_id') && ! $shop => $column === 'credit'
                ? "L'avoir de la boutique choisie est déjà utilisé ou n'est plus proposé ici."
                : "Le compte de la boutique choisie est déjà soldé ou n'est plus proposé ici.",
            old('purchase_id') && ! $purchase => "La facture choisie est déjà soldée ou n'est plus proposée.",
            default => null,
        };
        if ($gone) {
            // Le montant visait ce qui a disparu : il se saisit de nouveau, avec le reste du choix.
            $request->session()->now('_old_input', ['amount' => ''] + $request->session()->getOldInput());
        }

        $places = RecordSupplierPayment::places($request->user());
        $asked = (string) $request->query('place');

        return [
            'supplier' => $supplier,
            'accounts' => $accounts,
            'gone' => $gone,
            'places' => $places,
            'choosesShop' => $request->user()->isPatron(),
            'config' => [
                'accounts' => $accounts,
                'shop' => $shop['id'] ?? '',
                'purchase' => $purchase['id'] ?? '',
                'place' => old('place', isset($places[$asked]) ? $asked : 'tiroir'),
                'amount' => old('amount'),
            ],
        ];
    }

    /**
     * @return array{shop_id: int, source: SupplierPaymentSource, place: ?CashPlace, bucket: ?CashBucket, amount: mixed, reference: ?string, paid_on: ?string, note: ?string, purchase_id: ?int, idempotency_key: string}
     */
    private function validated(Request $request, ShopContext $context): array
    {
        $user = $request->user();
        // Le compte montré par le formulaire, même si le patron a changé de boutique consultée dans un autre onglet.
        $request->merge(['shop_id' => $user->isPatron() ? ($request->input('shop_id') ?: $context->shopId()) : $user->shop_id]);

        $data = $request->validate([
            'shop_id' => ['required', 'integer', Rule::exists('shops', 'id')],
            'purchase_id' => ['nullable', 'integer'],
            'place' => ['required', Rule::in(array_keys(RecordSupplierPayment::places($user)))],
            'bucket' => ['nullable', 'required_unless:place,banque', Rule::enum(CashBucket::class)],
            'amount' => ['required', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:100'],
            'paid_on' => ['nullable', 'string'],
            'note' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
        ], [
            'shop_id.required' => 'Choisissez la boutique.',
            'shop_id.exists' => 'Choisissez la boutique.',
            'bucket.required_unless' => 'Choisissez le moyen de paiement.',
            'place.in' => "Vous n'avez pas le droit de choisir ce lieu.",
        ], ['purchase_id' => 'facture', 'place' => 'lieu', 'bucket' => 'moyen', 'amount' => 'montant', 'reference' => 'référence', 'paid_on' => 'date', 'note' => 'note']);

        $place = CashPlace::tryFrom($data['place']);

        return [
            'shop_id' => (int) $data['shop_id'],
            'purchase_id' => isset($data['purchase_id']) ? (int) $data['purchase_id'] : null,
            'source' => $place ? SupplierPaymentSource::Caisse : SupplierPaymentSource::from($data['place']),
            'place' => $place,
            'bucket' => CashBucket::tryFrom($data['bucket'] ?? ''),
            'reference' => $data['reference'] ?? null,
            'paid_on' => $data['paid_on'] ?? null,
            'note' => $data['note'] ?? null,
        ] + $data;
    }

    private function run(callable $fn): SupplierPayment
    {
        try {
            return $fn();
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }
    }
}
