<?php

namespace App\Http\Controllers;

use App\Models\Shop;
use App\Support\ShopContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ShopContextController extends Controller
{
    public function update(Request $request, ShopContext $context): RedirectResponse
    {
        abort_unless($context->canSwitch(), 403);

        $data = $request->validate(['shop_id' => ['nullable', 'integer']]);
        $shopId = isset($data['shop_id']) ? (int) $data['shop_id'] : null;

        $context->select($shopId);

        activity('contexte')->tap(fn ($activity) => $activity->shop_id = null)->log('Boutique consultée : '.($shopId ? Shop::find($shopId)->displayName() : 'toutes les boutiques'));

        return back();
    }
}
