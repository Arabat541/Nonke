<?php

namespace Database\Factories;

use App\Models\PhoneModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PhoneModel>
 */
class PhoneModelFactory extends Factory
{
    public function definition(): array
    {
        return [
            'brand' => 'Marque',
            'name' => 'Modèle '.fake()->unique()->numerify('####'),
            'category' => 'telephone',
            'is_active' => true,
        ];
    }
}
