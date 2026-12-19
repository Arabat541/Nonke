<?php

namespace App\Http\Controllers;

use App\Http\Requests\CustomerRequest;
use App\Models\Customer;
use App\Support\Phone;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $customer = Customer::create([...$request->validated(), 'origin_shop_id' => $context->shopId()]);

        if ($request->wantsJson()) {
            return response()->json(['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone], 201);
        }

        return redirect()->route('clients.show', $customer)->with('status', "Client {$customer->name} créé.");
    }

    public function show(Customer $customer): View
    {
        // Les ventes suivent la portée de la boutique : un vendeur ne voit que les achats faits chez lui.
        return view('customers.show', [
            'customer' => $customer->load('originShop'),
            'sales' => $customer->sales()->with('shop')->latest('id')->paginate(25, pageName: 'achats'),
        ]);
    }

    public function edit(Customer $customer): View
    {
        return view('customers.form', ['customer' => $customer]);
    }

    public function update(CustomerRequest $request, Customer $customer): RedirectResponse
    {
        $customer->update($request->validated());

        return redirect()->route('clients.show', $customer)->with('status', 'Fiche enregistrée.');
    }

    public function archive(Customer $customer): RedirectResponse
    {
        $customer->update(['archived_at' => now()]);

        return back()->with('status', "Client {$customer->name} archivé.");
    }

    public function restore(Customer $customer): RedirectResponse
    {
        $customer->update(['archived_at' => null]);

        return back()->with('status', "Client {$customer->name} réactivé.");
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
