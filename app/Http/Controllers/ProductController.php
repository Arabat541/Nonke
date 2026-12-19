<?php

namespace App\Http\Controllers;

use App\Actions\Stock\SetProductPrice;
use App\Exceptions\StockRuleViolation;
use App\Models\Product;
use App\Support\StockHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function show(Request $request, Product $product): View
    {
        $user = $request->user();

        return view('stock.product', [
            'product' => $product->load('accessory', 'shop'),
            'history' => StockHistory::forProduct($product, $user),
            'showCosts' => $user->can('marges.voir'),
            'canPrice' => $user->can('prix.fixer_occasion'),
        ]);
    }

    public function update(Request $request, Product $product, SetProductPrice $action): RedirectResponse
    {
        abort_unless($request->user()->can('prix.fixer_occasion'), 403);

        $data = $request->validate([
            'sale_price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'alert_threshold' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        try {
            $action->handle($request->user(), $product, $data['sale_price'] ?? null, (int) $data['alert_threshold'], $request->boolean('confirm_below_cost'));
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('accessoires-stock.show', $product)->with('status', 'Prix et seuil enregistrés.');
    }
}
