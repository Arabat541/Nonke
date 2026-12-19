<?php

namespace Database\Factories;

use App\Enums\CustomerLevel;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'phone' => '07'.fake()->unique()->numerify('########'),
            'address' => fake()->optional()->streetAddress(),
            'level' => CustomerLevel::Simple,
        ];
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }
}
