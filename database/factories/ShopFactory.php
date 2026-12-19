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
        $ville = fake()->randomElement(['Abengourou', 'Agnibilékrou', 'Bondoukou', 'Daoukro', 'Bouaké', 'Yamoussoukro', 'Daloa', 'Korhogo', 'Man', 'Gagnoa', 'San-Pédro', 'Divo']);

        return [
            'name' => 'Nonké',
            'city' => $ville,
            'address' => 'Quartier Commerce',
            'phone_1' => '07'.fake()->numerify('########'),
            'receipt_prefix' => strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $ville), 0, 3)).fake()->unique()->numerify('##'),
            'is_active' => true,
        ];
    }

    public function archived(): static
    {
        return $this->state(['is_active' => false]);
    }
}
