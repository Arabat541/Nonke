<?php

namespace Database\Factories;

use App\Enums\SaleStatus;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Sale>
 */
class SaleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'seller_id' => User::factory(),
            'status' => SaleStatus::EnAttente,
            'subtotal' => 100000,
            'discount' => 0,
            'total' => 100000,
            'warranty_days' => 0,
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    public function paid(): static
    {
        return $this->state(fn () => [
            'status' => SaleStatus::Payee,
            'number' => 'V-'.fake()->unique()->numerify('######'),
            'paid_at' => now(),
        ]);
    }
}
