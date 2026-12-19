<?php

namespace Database\Factories;

use App\Models\Accessory;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'accessory_id' => Accessory::factory(),
            'quantity' => 10,
            'alert_threshold' => 0,
            'average_cost' => 1500,
            'sale_price' => 3000,
        ];
    }
}
