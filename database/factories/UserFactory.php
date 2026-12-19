<?php

namespace Database\Factories;

use App\Actions\CreateUser;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Utiliser de préférence les états patron(), gerant($shop) ou vendeur($shop) :
 * ils donnent le rôle et copient ses droits par défaut, comme CreateUser.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'phone' => '07'.fake()->unique()->numerify('########'),
            'email' => null,
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'is_active' => true,
        ];
    }

    public function patron(): static
    {
        return $this->state(['shop_id' => null])->withRole('patron');
    }

    public function gerant(Shop $shop): static
    {
        return $this->state(['shop_id' => $shop->id])->withRole('gerant');
    }

    public function vendeur(Shop $shop): static
    {
        return $this->state(['shop_id' => $shop->id])->withRole('vendeur');
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    protected function withRole(string $role): static
    {
        return $this->afterCreating(function (User $user) use ($role) {
            $user->assignRole($role);
            $user->syncPermissions(CreateUser::defaultPermissions($role));
        });
    }
}
