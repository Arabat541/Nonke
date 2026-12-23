<?php

namespace App\Http\Controllers;

use App\Http\Requests\SupplierRequest;
use App\Models\Supplier;
use App\Support\Phone;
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
    public function index(Request $request): View
    {
        abort_unless(SupplierAccess::seesSuppliers($request->user()), 403);

        $q = trim((string) $request->query('q'));
        $digits = Phone::normalize($q);
        $escaped = addcslashes($q, '%_\\');

        $suppliers = Supplier::query()
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($digits, $escaped) {
                $w->where('name', 'like', "%{$escaped}%");
                if ($digits !== '') {
                    $w->orWhere('phone', 'like', "%{$digits}%")->orWhere('phone2', 'like', "%{$digits}%");
                }
            }))
            ->orderBy('name')->paginate(25)->withQueryString();

        return view('suppliers.index', ['suppliers' => $suppliers, 'q' => $q]);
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

    public function show(Request $request, Supplier $supplier): View
    {
        abort_unless(SupplierAccess::seesSuppliers($request->user()), 403);

        return view('suppliers.show', ['supplier' => $supplier]);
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
            // Attend une facture en cours d'enregistrement (verrou partagé de RecordPurchase) avant de lire les comptes.
            $locked = Supplier::whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            if (! SupplierAccount::isSettled($locked->id)) {
                throw ValidationException::withMessages(['general' => "{$locked->name} a encore un reste dû ou un avoir dans une boutique : soldez son compte avant d'archiver la fiche."]);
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
