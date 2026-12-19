<?php

namespace Database\Seeders;

use App\Actions\CreateUser;
use App\Actions\Sales\CancelSale;
use App\Actions\Sales\RecordSale;
use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\RecordInventoryCount;
use App\Actions\Stock\RecordInventoryScan;
use App\Actions\Stock\RecordPurchase;
use App\Actions\Stock\ReviewInventory;
use App\Actions\Stock\SendTransfer;
use App\Actions\Stock\ValidateInventory;
use App\Enums\DeviceStatus;
use App\Models\Accessory;
use App\Models\Customer;
use App\Models\Device;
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
 * un gérant et un vendeur par boutique, un catalogue et un arrivage par boutique, un transfert reçu, un transfert en alerte, un inventaire validé, des clients et des ventes (payées dans chaque boutique, une en attente de validation, une annulée). Mot de passe de tous les comptes : « password ».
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

        $this->seedTransfersAndInventory($patron, $shopIds, $accessories[0]);
        $this->seedSales($shopIds, $accessories[0]);
        Auth::logout();
    }

    /**
     * Un transfert reçu, un inventaire validé avec un écart (dans la 2e boutique), puis un transfert
     * toujours en route depuis 30 heures, donc en alerte.
     *
     * @param  list<int>  $shopIds
     */
    private function seedTransfersAndInventory(User $patron, array $shopIds, Accessory $chargeur): void
    {
        [$from, $to] = $shopIds;
        $sendable = fn () => Device::withoutGlobalScopes()->where('shop_id', $from)->where('status', DeviceStatus::EnStock)
            ->whereNotNull('sale_price')->orderBy('id');

        $received = app(SendTransfer::class)->handle($patron, [
            'from_shop_id' => $from, 'to_shop_id' => $to, 'idempotency_key' => (string) Str::uuid(),
            'note' => 'Par le car du matin', 'imeis' => [$sendable()->value('imei')], 'accessories' => [],
        ]);
        app(ReceiveTransfer::class)->handle($patron, $received, []);

        $inventory = app(OpenInventory::class)->handle($patron, $to);
        foreach (Device::withoutGlobalScopes()->where('shop_id', $to)->whereIn('status', ReviewInventory::EXPECTED)->pluck('imei') as $imei) {
            app(RecordInventoryScan::class)->handle($inventory, $imei);
        }
        foreach (Product::withoutGlobalScopes()->where('shop_id', $to)->get() as $product) {
            $broken = $product->accessory_id === $chargeur->id;
            app(RecordInventoryCount::class)->handle($inventory, $product->accessory_id, $product->quantity - ($broken ? 1 : 0), $broken ? 'Casse' : null);
        }
        app(ValidateInventory::class)->handle($patron, $inventory);

        $late = app(SendTransfer::class)->handle($patron, [
            'from_shop_id' => $from, 'to_shop_id' => $to, 'idempotency_key' => (string) Str::uuid(),
            'note' => null, 'imeis' => [$sendable()->value('imei')], 'accessories' => [],
        ]);
        $late->update(['sent_at' => now()->subHours(30)]);
    }

    /**
     * Clients et ventes, toujours par les actions, au nom du vendeur de la boutique : une vente payée en deux parts
     * dans chaque boutique, une vente en attente de validation (remise au-dessus du plafond) dans la première,
     * une vente payée puis annulée par le patron dans la seconde.
     *
     * @param  list<int>  $shopIds
     */
    private function seedSales(array $shopIds, Accessory $chargeur): void
    {
        foreach ($shopIds as $n => $shopId) {
            $seller = User::where('shop_id', $shopId)->where('phone', $n === 0 ? '0202020202' : '0303030302')->firstOrFail();
            $customers = [
                Customer::create(['name' => $n === 0 ? 'Kouassi Aya' : 'Traoré Moussa', 'phone' => $n === 0 ? '0505050501' : '0505050503', 'origin_shop_id' => $shopId]),
                Customer::create(['name' => $n === 0 ? 'Koffi Yao' : 'Konaté Awa', 'phone' => $n === 0 ? '0505050502' : '0505050504', 'origin_shop_id' => $shopId]),
            ];
            $chargeurId = Product::withoutGlobalScopes()->where('shop_id', $shopId)->where('accessory_id', $chargeur->id)->value('id');

            $this->actAs($seller);
            $sell = function (Customer $customer, int $discount, bool $payNow) use ($seller, $shopId, $chargeurId) {
                $device = Device::withoutGlobalScopes()->where('shop_id', $shopId)->where('status', DeviceStatus::EnStock)
                    ->whereNotNull('sale_price')->orderBy('id')->firstOrFail();
                $total = $device->sale_price + 2 * 3000 - $discount;
                $payments = $payNow ? [
                    ['method' => 'especes', 'amount' => intdiv($total, 2)],
                    ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'DEMO'.$device->id, 'amount' => $total - intdiv($total, 2)],
                ] : [];

                return app(RecordSale::class)->handle($seller, [
                    'shop_id' => $shopId, 'idempotency_key' => (string) Str::uuid(), 'customer_id' => $customer->id,
                    'warranty_days' => 90, 'discount' => $discount, 'imeis' => [$device->imei],
                    'accessories' => [['product_id' => $chargeurId, 'quantity' => 2]], 'payments' => $payments,
                ]);
            };

            // Remise de 3 000 FCFA, sous le plafond de 5 % : encaissée tout de suite, en deux parts.
            $sell($customers[0], 3000, true);

            if ($n === 0) {
                // Remise de 40 000 FCFA, au-dessus du plafond : en attente de validation, appareil réservé.
                $sell($customers[1], 40000, false);
            } else {
                $cancelled = $sell($customers[1], 0, true);
                $this->actAs(User::where('phone', '0101010101')->firstOrFail());
                app(CancelSale::class)->handle(Auth::user(), $cancelled, 'Client revenu sur sa décision');
            }
        }
    }

    /** Se connecte au nom de l'utilisateur et remet à zéro le contexte de boutique mis en cache. */
    private function actAs(User $user): void
    {
        Auth::login($user);
        app()->forgetScopedInstances();
    }
}
