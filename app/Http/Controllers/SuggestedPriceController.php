<?php

namespace App\Http\Controllers;

use App\Actions\Stock\SuggestedPrice;
use App\Enums\DeviceCondition;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SuggestedPriceController extends Controller
{
    public function __invoke(Request $request, ShopContext $context, SuggestedPrice $suggest): JsonResponse
    {
        $data = $request->validate([
            'phone_model_id' => ['required', 'integer'],
            'condition' => ['required', 'in:neuf,occasion'],
            'shop_id' => ['nullable', 'integer'],
        ]);

        // Seul le patron en vue « toutes » choisit la boutique ; sinon, celle du contexte.
        $shopId = $context->isAllShops() ? ($data['shop_id'] ?? null) : $context->shopId();

        return response()->json([
            'price' => $shopId ? $suggest->for((int) $shopId, (int) $data['phone_model_id'], DeviceCondition::from($data['condition'])) : null,
        ]);
    }
}
