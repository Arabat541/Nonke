<?php

namespace App\Http\Controllers;

use App\Http\Requests\ShopRequest;
use App\Models\RecurringExpense;
use App\Models\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ShopController extends Controller
{
    public function index(): View
    {
        $shops = Shop::withCount(['users as staff_count' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('city')->get()->partition->is_active;

        return view('shops.index', ['active' => $shops[0], 'archived' => $shops[1]]);
    }

    public function create(): View
    {
        return view('shops.create', ['shop' => new Shop(['name' => 'Nonké'])]);
    }

    public function store(ShopRequest $request): RedirectResponse
    {
        $shop = Shop::create($request->safe()->except('logo'));
        $this->storeLogo($request, $shop);

        return redirect()->route('boutiques.index')->with('status', "Boutique {$shop->displayName()} créée.");
    }

    public function edit(Shop $shop): View
    {
        return view('shops.edit', [
            'shop' => $shop,
            'expenses' => RecurringExpense::withoutGlobalScopes()->where('shop_id', $shop->id)->orderByDesc('active')->orderBy('next_due_on')->get(),
        ]);
    }

    public function update(ShopRequest $request, Shop $shop): RedirectResponse
    {
        $shop->update($request->safe()->except('logo'));
        $this->storeLogo($request, $shop);

        return redirect()->route('boutiques.index')->with('status', "Boutique {$shop->displayName()} enregistrée.");
    }

    public function archive(Shop $shop): RedirectResponse
    {
        $shop->update(['is_active' => false]);

        return back()->with('status', "Boutique {$shop->displayName()} archivée. Ses comptes ne peuvent plus se connecter.");
    }

    public function restore(Shop $shop): RedirectResponse
    {
        $shop->update(['is_active' => true]);

        return back()->with('status', "Boutique {$shop->displayName()} réactivée.");
    }

    private function storeLogo(ShopRequest $request, Shop $shop): void
    {
        if ($request->hasFile('logo')) {
            $shop->update(['logo_path' => $request->file('logo')->store("shops/{$shop->id}", 'public')]);
        }
    }
}
