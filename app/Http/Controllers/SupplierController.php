<?php

namespace App\Http\Controllers;

use App\Enums\SupplierReturnStatus;
use App\Http\Requests\SupplierRequest;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierReturn;
use App\Support\Phone;
use App\Support\ShopContext;
use App\Support\SupplierAccess;
use App\Support\SupplierAccount;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SupplierController extends Controller
{
    public function index(Request $request, ShopContext $context): View
    {
        abort_unless(SupplierAccess::seesSuppliers($request->user()), 403);

        $q = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $digits = Phone::normalize($q);
        $escaped = addcslashes($q, '%_\\');

        // Sans le droit aux montants, ni soldes, ni tri par solde.
        $showMoney = SupplierAccess::seesAmounts($request->user());
        $sort = $showMoney && in_array($request->query('tri'), ['solde', 'retard'], true) ? $request->query('tri') : 'nom';

        $suppliers = Supplier::query()
            ->when($showMoney, fn ($query) => $query->select('suppliers.*', 'account.due', 'account.late', 'account.credit')
                ->leftJoinSub(SupplierAccount::totalsBy('supplier_id', $context->shopId()), 'account', 'account.supplier_id', '=', 'suppliers.id'))
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($digits, $escaped) {
                $w->where('name', 'like', "%{$escaped}%");
                if ($digits !== '') {
                    $w->orWhere('phone', 'like', "%{$digits}%")->orWhere('phone2', 'like', "%{$digits}%");
                }
            }))
            ->when($sort === 'retard', fn ($query) => $query->orderByRaw('COALESCE(account.late, 0) DESC'))
            ->when($sort !== 'nom', fn ($query) => $query->orderByRaw('COALESCE(account.due, 0) DESC, COALESCE(account.credit, 0)'))
            ->orderBy('name')->paginate(25)->withQueryString();

        return view('suppliers.index', ['suppliers' => $suppliers, 'q' => $q, 'sort' => $sort, 'showMoney' => $showMoney, 'allShops' => $context->isAllShops()]);
    }

    public function create(): View
    {
        return view('suppliers.form', ['supplier' => new Supplier(['payment_terms_days' => 0, 'warranty_days' => 0])]);
    }

    public function store(SupplierRequest $request): RedirectResponse|JsonResponse
    {
        $supplier = $this->savingUniqueName(
            $request->validated()['name'],
            fn () => Supplier::create($request->validated()),
        );

        if ($request->expectsJson()) {
            return response()->json($supplier->only('id', 'name', 'payment_terms_days', 'warranty_days'), 201);
        }

        return redirect()->route('fournisseurs.show', $supplier)->with('status', "Fournisseur {$supplier->name} créé.");
    }

    /** Coordonnées et factures ; comptes (un par boutique) et paiements pour qui voit les montants. */
    public function show(Request $request, Supplier $supplier, ShopContext $context): View
    {
        $user = $request->user();
        abort_unless(SupplierAccess::seesSuppliers($user), 403);
        $showMoney = SupplierAccess::seesAmounts($user);

        return view('suppliers.show', [
            'supplier' => $supplier,
            'showMoney' => $showMoney,
            'showShop' => $context->isAllShops(),
            'canPay' => $user->can('fournisseurs.payer'),
            'accounts' => $showMoney
                ? SupplierAccount::totalsBy('shop_id', $context->shopId())->where('e.supplier_id', $supplier->id)->orderBy('e.shop_id')->with('shop')->get()
                : collect(),
            'purchases' => $supplier->purchases()->with('shop')
                ->when($showMoney, fn ($query) => $query->withAccount())
                ->orderByDesc('purchased_on')->orderByDesc('id')->paginate(25)->withQueryString(),
            'payments' => $showMoney
                ? SupplierPayment::where('supplier_id', $supplier->id)->with(['cashMovement', 'cancellation', 'user', 'shop'])
                    ->latest('id')->paginate(25, pageName: 'paiements')->withQueryString()
                : null,
            'returns' => $user->can('fournisseurs.retourner')
                ? SupplierReturn::where('supplier_id', $supplier->id)->with('shop')->withPending()->latest('id')->paginate(25, pageName: 'retours')->withQueryString()
                : null,
        ]);
    }

    public function edit(Supplier $supplier): View
    {
        return view('suppliers.form', ['supplier' => $supplier]);
    }

    public function update(SupplierRequest $request, Supplier $supplier): RedirectResponse
    {
        $this->savingUniqueName($request->validated()['name'], fn () => $supplier->update($request->validated()));

        return redirect()->route('fournisseurs.show', $supplier)->with('status', 'Fiche enregistrée.');
    }

    public function archive(Supplier $supplier): RedirectResponse
    {
        DB::transaction(function () use ($supplier) {
            // Attend une facture ou un retour en cours d'enregistrement (verrou partagé de LocksSupplier) avant de lire.
            $locked = Supplier::whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            if (! SupplierAccount::isSettled($locked->id)) {
                throw ValidationException::withMessages(['general' => "{$locked->name} a encore un reste dû ou un avoir dans une boutique : soldez son compte avant d'archiver la fiche."]);
            }

            // Dans toutes les boutiques, même si le patron n'en consulte qu'une.
            if (SupplierReturn::withoutGlobalScope('shop')->where('supplier_id', $locked->id)->where('status', SupplierReturnStatus::Envoye)->exists()) {
                throw ValidationException::withMessages(['general' => "{$locked->name} a encore un retour sans réponse : notez sa réponse ou annulez le retour avant d'archiver la fiche."]);
            }

            $locked->update(['archived_at' => now()]);
        });

        return back()->with('status', "Fournisseur {$supplier->name} archivé.");
    }

    public function restore(Supplier $supplier): RedirectResponse
    {
        $supplier->update(['archived_at' => null]);

        return back()->with('status', "Fournisseur {$supplier->name} réactivé.");
    }

    /**
     * Le contrôle d'unicité de la requête laisse passer une création simultanée : l'index unique de la base
     * tranche, et on répond comme la validation (erreur sur le nom), pas par une 500.
     */
    private function savingUniqueName(string $name, \Closure $save): mixed
    {
        try {
            return $save();
        } catch (QueryException $e) {
            $other = ($e->errorInfo[1] ?? null) === 1062 ? Supplier::where('name', $name)->first() : null;
            if (! $other) {
                throw $e;
            }

            throw ValidationException::withMessages(['name' => $other->nameTakenMessage()]);
        }
    }
}
