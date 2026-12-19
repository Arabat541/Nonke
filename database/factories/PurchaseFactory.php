<?php

namespace Database\Factories;

use App\Models\Purchase;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Purchase>
 */
class PurchaseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'supplier' => 'Fournisseur',
            'invoice_number' => null,
            'purchased_on' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
