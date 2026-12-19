<?php

namespace Database\Factories;

use App\Enums\TransferStatus;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StockTransfer>
 */
class StockTransferFactory extends Factory
{
    public function definition(): array
    {
        return [
            'from_shop_id' => Shop::factory(),
            'to_shop_id' => Shop::factory(),
            'number' => 'T-'.fake()->unique()->numerify('######'),
            'status' => TransferStatus::EnTransit,
            'sent_by' => User::factory(),
            'sent_at' => now(),
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
