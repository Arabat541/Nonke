<?php

namespace App\Http\Controllers;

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
        ]);
    }
}
