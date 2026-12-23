<?php

namespace App\Http\Controllers;

use App\Http\Requests\CustomerRequest;
use App\Models\Customer;
use App\Support\Phone;
use App\Support\ShopContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q'));
        $customers = $this->matching($q, activeOnly: false)
            ->orderBy('name')->paginate(25)->withQueryString();

        return view('customers.index', ['customers' => $customers, 'q' => $q]);
    }

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        if ($q === '') {
            return response()->json([]);
        }

        return response()->json(
            $this->matching($q)->orderBy('name')->limit(10)->get()
                ->map(fn (Customer $c) => ['id' => $c->id, 'name' => $c->name, 'phone_formatted' => Phone::format($c->phone)])
                ->values()
        );
    }

    public function create(): View
    {
        return view('customers.form', ['customer' => new Customer]);
    }

    public function store(CustomerRequest $request, ShopContext $context): RedirectResponse|JsonResponse
    {
        $customer = $this->savingUniquePhone(
            $request->validated()['phone'],
            fn () => Customer::create([...$request->validated(), 'origin_shop_id' => $context->shopId()]),
        );

        if ($request->wantsJson()) {
            return response()->json([
                'id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone,
                'phone_formatted' => Phone::format($customer->phone),
            ], 201);
        }

        return redirect()->route('clients.show', $customer)->with('status', "Client {$customer->name} créé.");
    }

    public function show(Customer $customer): View
    {
        // Les ventes suivent la portée de la boutique : un vendeur ne voit que les achats faits chez lui.
        return view('customers.show', [
            'customer' => $customer->load('originShop'),
            // Crédits et pièces suivent la même portée ; un retard ailleurs est signalé sans détail.
            'credits' => $customer->creditPlans()->with(['sale', 'shop', 'device.phoneModel', 'installments.allocations'])->latest('id')->get(),
            'late' => $customer->lateFlags(app(ShopContext::class)->shopId()),
            'identities' => $customer->identities()->with('shop')->latest('id')->get(),
            'sales' => $customer->sales()->with(['shop', 'tradeIn', 'creditPlan.installments'])->latest('id')->paginate(25, pageName: 'achats'),
        ]);
    }

    public function edit(Customer $customer): View
    {
        return view('customers.form', ['customer' => $customer]);
    }

    public function update(CustomerRequest $request, Customer $customer): RedirectResponse
    {
        $this->savingUniquePhone($request->validated()['phone'], fn () => $customer->update($request->validated()));

        return redirect()->route('clients.show', $customer)->with('status', 'Fiche enregistrée.');
    }

    public function archive(Customer $customer): RedirectResponse
    {
        if ($customer->hasOpenCredit()) {
            return back()->withErrors(['customer' => 'Ce client a un crédit en cours : sa fiche ne peut pas être archivée.']);
        }

        $customer->update(['archived_at' => now()]);

        return back()->with('status', "Client {$customer->name} archivé.");
    }

    public function restore(Customer $customer): RedirectResponse
    {
        $customer->update(['archived_at' => null]);

        return back()->with('status', "Client {$customer->name} réactivé.");
    }

    /**
     * Le contrôle d'unicité de la requête laisse passer une création simultanée : l'index unique de la base
     * tranche, et on répond comme la validation (erreur sur le numéro), pas par une 500.
     */
    private function savingUniquePhone(string $phone, \Closure $save): mixed
    {
        try {
            return $save();
        } catch (QueryException $e) {
            $other = ($e->errorInfo[1] ?? null) === 1062 ? Customer::where('phone', $phone)->first() : null;
            if (! $other) {
                throw $e;
            }

            throw ValidationException::withMessages(['phone' => $other->phoneTakenMessage()]);
        }
    }

    private function matching(string $q, bool $activeOnly = true)
    {
        $digits = Phone::normalize($q);
        $escaped = addcslashes($q, '%_\\');

        return Customer::query()
            ->when($activeOnly, fn ($query) => $query->active())
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($digits, $escaped) {
                $w->where('name', 'like', "%{$escaped}%");
                if ($digits !== '') {
                    $w->orWhere('phone', 'like', '%'.$digits.'%');
                }
            }));
    }
}
