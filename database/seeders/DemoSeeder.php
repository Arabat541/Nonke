<?php

namespace Database\Seeders;

use App\Actions\CreateUser;
use App\Models\Shop;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Données d'essai locales (jamais en production) : 2 boutiques, un patron,
 * un gérant et un vendeur par boutique. Mot de passe de tous les comptes : « password ».
 *
 *   php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public function run(CreateUser $createUser): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder est réservé aux essais locaux.');
        }

        $createUser->handle(['name' => 'Patron Essai', 'phone' => '0101010101', 'password' => 'password', 'role' => 'patron']);

        $shops = [
            ['city' => 'Abengourou', 'receipt_prefix' => 'ABG', 'address' => 'Quartier Commerce', 'phone_1' => '0707070707',
                'gerant' => ['Gérant Abengourou', '0202020201'], 'vendeur' => ['Vendeur Abengourou', '0202020202']],
            ['city' => 'Agnibilékrou', 'receipt_prefix' => 'AGN', 'address' => null, 'phone_1' => null,
                'gerant' => ['Gérant Agnibilékrou', '0303030301'], 'vendeur' => ['Vendeur Agnibilékrou', '0303030302']],
        ];

        foreach ($shops as $data) {
            $shop = Shop::create([
                'name' => 'Nonké',
                'city' => $data['city'],
                'receipt_prefix' => $data['receipt_prefix'],
                'address' => $data['address'],
                'phone_1' => $data['phone_1'],
            ]);

            foreach (['gerant', 'vendeur'] as $role) {
                [$name, $phone] = $data[$role];
                $createUser->handle(['name' => $name, 'phone' => $phone, 'password' => 'password', 'role' => $role, 'shop_id' => $shop->id]);
            }
        }
    }
}
