<?php

namespace Database\Factories;

use App\Models\Accessory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Accessory>
 */
class AccessoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Article '.fake()->unique()->numerify('####'),
            'category' => 'Chargeur',
            'is_active' => true,
        ];
    }
}
