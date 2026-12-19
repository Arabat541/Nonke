<?php

namespace App\Actions\Stock;

use App\Enums\DeviceCondition;
use App\Models\Device;

/**
 * Prix proposé à l'entrée en stock : celui du dernier appareil du même modèle et du même état
 * entré dans cette boutique.
 */
class SuggestedPrice
{
    public function for(int $shopId, int $phoneModelId, DeviceCondition $condition): ?int
    {
        $price = Device::withoutGlobalScope('shop')
            ->where('shop_id', $shopId)
            ->where('phone_model_id', $phoneModelId)
            ->where('condition', $condition)
            ->whereNotNull('sale_price')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->value('sale_price');

        return $price === null ? null : (int) $price;
    }
}
