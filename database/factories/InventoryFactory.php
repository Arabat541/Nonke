<?php

namespace Database\Factories;

use App\Enums\InventoryStatus;
use App\Models\Inventory;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Inventory>
 */
class InventoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'status' => InventoryStatus::Ouvert,
            'opened_by' => User::factory(),
        ];
    }
}
