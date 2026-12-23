<?php

namespace Database\Factories;

use App\Models\Purchase;
use App\Models\Supplier;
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
            'supplier_id' => Supplier::factory(),
            'supplier' => fn (array $attributes) => Supplier::find($attributes['supplier_id'])?->name ?? 'Fournisseur',
            'invoice_number' => null,
            'purchased_on' => now()->toDateString(),
            'due_on' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
