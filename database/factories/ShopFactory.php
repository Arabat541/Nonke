<?php

namespace Database\Factories;

use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shop>
 */
class ShopFactory extends Factory
{
    public function definition(): array
    {
        // Noms neutres : un nom réel (Abengourou…) pourrait coïncider avec ceux qu'un test vérifie.
        $ville = 'Ville '.fake()->unique()->numerify('###');

        return [
            'name' => 'Nonké',
            'city' => $ville,
            'address' => 'Quartier Commerce',
            'phone_1' => '07'.fake()->numerify('########'),
            'receipt_prefix' => 'T'.fake()->unique()->numerify('####'),
            'is_active' => true,
        ];
    }

    public function archived(): static
    {
        return $this->state(['is_active' => false]);
    }
}
