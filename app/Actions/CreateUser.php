<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class CreateUser
{
    /**
     * Crée un compte, lui donne son rôle et copie les droits par défaut du rôle sur le compte.
     *
     * @param  array{name: string, phone: string, email?: ?string, password: string, role: string, shop_id?: ?int}  $data
     */
    public function handle(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $role = $data['role'];

            $user = User::create([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
                'password' => $data['password'],
                'shop_id' => $role === 'patron' ? null : ($data['shop_id'] ?? null),
            ]);

            $user->assignRole($role);
            $user->syncPermissions(self::defaultPermissions($role));

            return $user;
        });
    }

    /**
     * @return list<string>
     */
    public static function defaultPermissions(string $role): array
    {
        $defaults = config("nonke_permissions.defaults.$role", []);

        return $defaults === '*' ? array_keys(config('nonke_permissions.labels')) : $defaults;
    }
}
