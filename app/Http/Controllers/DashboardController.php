<?php

namespace App\Http\Controllers;

use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\Product;
use App\Models\Shop;
use App\Support\ShopContext;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, ShopContext $context): View
    {
        $user = $request->user();

        $shops = $user->isPatron() && $context->isAllShops()
            ? Shop::active()->withCount(['users as staff_count' => fn ($q) => $q->where('is_active', true)])->orderBy('city')->get()
            : collect();

        return view('dashboard', [
            'user' => $user,
            'shop' => $context->shop(),
            'shops' => $shops,
            // Compteurs de la boutique consultée (ou de toutes pour le patron en vue « toutes »).
            'stock' => [
                'devices' => Device::where('status', '!=', DeviceStatus::Vendu)->count(),
                'below' => Product::where('alert_threshold', '>', 0)->whereColumn('quantity', '<=', 'alert_threshold')->count(),
                'newWithoutPrice' => $user->isPatron()
                    ? Device::where('condition', DeviceCondition::Neuf)->whereNull('sale_price')->whereIn('status', DeviceStatus::sellable())->count()
                    : 0,
            ],
        ]);
    }
}
