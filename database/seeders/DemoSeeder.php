<?php

namespace Database\Seeders;

use App\Actions\CreateUser;
use App\Actions\Stock\RecordPurchase;
use App\Models\Accessory;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Données d'essai locales (jamais en production) : 2 boutiques, un patron,
 * un gérant et un vendeur par boutique, un catalogue et un arrivage par boutique. Mot de passe de tous les comptes : « password ».
 *
 *   php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public function run(CreateUser $createUser, RecordPurchase $recordPurchase): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder est réservé aux essais locaux.');
        }

        $patron = $createUser->handle(['name' => 'Patron Essai', 'phone' => '0101010101', 'password' => 'password', 'role' => 'patron']);

        $shops = [
            ['city' => 'Abengourou', 'receipt_prefix' => 'ABG', 'address' => 'Quartier Commerce', 'phone_1' => '0707070707',
                'gerant' => ['Gérant Abengourou', '0202020201'], 'vendeur' => ['Vendeur Abengourou', '0202020202']],
            ['city' => 'Agnibilékrou', 'receipt_prefix' => 'AGN', 'address' => null, 'phone_1' => null,
                'gerant' => ['Gérant Agnibilékrou', '0303030301'], 'vendeur' => ['Vendeur Agnibilékrou', '0303030302']],
        ];

        $shopIds = [];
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

            $shopIds[] = $shop->id;
        }

        $this->seedStock($patron, $recordPurchase, $shopIds);
    }

    /**
     * Catalogue et un arrivage par boutique, enregistrés par le patron. Le gérant d'Abengourou reçoit le droit d'achat.
     *
     * @param  list<int>  $shopIds
     */
    private function seedStock(User $patron, RecordPurchase $recordPurchase, array $shopIds): void
    {
        $models = collect([
            ['Samsung', 'Galaxy A15', 'telephone'], ['Samsung', 'Galaxy A05', 'telephone'], ['Tecno', 'Spark 20', 'telephone'],
            ['Infinix', 'Hot 40i', 'telephone'], ['Apple', 'iPhone 11', 'telephone'], ['Samsung', 'Galaxy Tab A9', 'tablette'],
        ])->map(fn ($m) => PhoneModel::create(['brand' => $m[0], 'name' => $m[1], 'category' => $m[2]]));

        $accessories = collect([
            ['Chargeur rapide 25 W USB-C', 'Chargeur'], ['Câble USB-C 1 m', 'Câble'], ['Écouteurs filaires', 'Audio'], ['Coque silicone A15', 'Coque'],
        ])->map(fn ($a) => Accessory::create(['name' => $a[0], 'category' => $a[1]]));

        User::where('phone', '0202020201')->first()?->givePermissionTo('stock.acheter');

        Auth::login($patron);
        $imei = 352099000000000;
        foreach ($shopIds as $n => $shopId) {
            $devices = [];
            foreach ([[0, 'neuf', 95000, 120000], [0, 'occasion', 70000, 90000], [1, 'neuf', 60000, null], [2, 'neuf', 55000, 72000], [4, 'occasion', 120000, 160000], [5, 'neuf', 85000, null]] as [$m, $condition, $cost, $price]) {
                $devices[] = ['phone_model_id' => $models[$m]->id, 'imei' => (string) $imei++, 'condition' => $condition,
                    'acquisition_cost' => $cost, 'sale_price' => $price, 'storage' => '128 Go', 'color' => 'Noir'];
            }

            $recordPurchase->handle($patron, [
                'shop_id' => $shopId, 'supplier' => 'Grossiste Adjamé', 'invoice_number' => 'F-'.(100 + $n),
                'purchased_on' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
                'devices' => $devices,
                'accessories' => [
                    ['accessory_id' => $accessories[0]->id, 'quantity' => 20, 'unit_cost' => 1500, 'sale_price' => 3000],
                    ['accessory_id' => $accessories[1]->id, 'quantity' => 30, 'unit_cost' => 500, 'sale_price' => 1500],
                    ['accessory_id' => $accessories[2]->id, 'quantity' => 2, 'unit_cost' => 1000, 'sale_price' => 2500],
                ],
            ]);
        }
        Product::withoutGlobalScopes()->where('accessory_id', $accessories[2]->id)->get()->each->update(['alert_threshold' => 5]);
        Auth::logout();
    }
}
