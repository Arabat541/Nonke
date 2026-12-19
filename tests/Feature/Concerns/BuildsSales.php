<?php

namespace Tests\Feature\Concerns;

use App\Actions\Sales\RecordSale;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Models\Accessory;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Str;

/**
 * Deux boutiques (A et B), un patron, un gérant et un vendeur par boutique, un stock cohérent
 * (chaque quantité d'accessoire égale à la somme de ses mouvements).
 */
trait BuildsSales
{
    protected Shop $a;

    protected Shop $b;

    protected User $patron;

    protected User $gerantA;

    protected User $vendeurA;

    protected User $gerantB;

    protected User $vendeurB;

    protected Customer $customer;

    protected function setUpSales(): void
    {
        $this->seed([RolesAndPermissionsSeeder::class, SettingsSeeder::class]);
        $this->a = Shop::factory()->create(['receipt_prefix' => 'ABG', 'city' => 'Ville Alpha']);
        $this->b = Shop::factory()->create(['receipt_prefix' => 'BBB', 'city' => 'Ville Beta']);
        $this->patron = User::factory()->patron()->create();
        $this->gerantA = User::factory()->gerant($this->a)->create();
        $this->vendeurA = User::factory()->vendeur($this->a)->create();
        $this->gerantB = User::factory()->gerant($this->b)->create();
        $this->vendeurB = User::factory()->vendeur($this->b)->create();
        $this->customer = Customer::factory()->create();
    }

    protected function deviceIn(Shop $shop, array $attributes = []): Device
    {
        return Device::factory()->for($shop)->create($attributes + [
            'status' => DeviceStatus::EnStock, 'acquisition_cost' => 200000, 'repair_cost' => 0, 'sale_price' => 250000,
        ]);
    }

    protected function productIn(Shop $shop, ?Accessory $accessory = null, int $quantity = 10, int $cost = 1500, ?int $price = 3000): Product
    {
        $product = Product::factory()->for($shop)->create([
            'accessory_id' => ($accessory ?? Accessory::factory()->create())->id,
            'quantity' => $quantity, 'average_cost' => $cost, 'sale_price' => $price,
        ]);
        StockMovement::create([
            'shop_id' => $shop->id, 'item_type' => 'product', 'item_id' => $product->id,
            'type' => MovementType::Achat, 'quantity' => $quantity, 'unit_cost' => $cost,
        ]);

        return $product;
    }

    /** Vente en boutique A par le vendeur de A (ou l'acteur donné) ; $overrides remplace les champs de $data. */
    protected function sell(array $overrides = [], ?User $actor = null): Sale
    {
        $actor ??= $this->vendeurA;
        $this->actAs($actor);

        return app(RecordSale::class)->handle($actor, $overrides + [
            'shop_id' => $actor->shop_id ?? $this->a->id,
            'idempotency_key' => (string) Str::uuid(),
            'customer_id' => $this->customer->id,
            'warranty_days' => 0,
            'discount' => 0,
            'imeis' => [],
            'accessories' => [],
            'payments' => [],
        ]);
    }

    protected function actAs(User $user): void
    {
        $this->actingAs($user);
        app()->forgetScopedInstances();
    }

    protected function assertQuantitiesMatchMovements(): void
    {
        foreach (Product::withoutGlobalScopes()->get() as $product) {
            $sum = (int) StockMovement::withoutGlobalScopes()->where('item_type', 'product')->where('item_id', $product->id)->sum('quantity');
            $this->assertSame($sum, $product->quantity, "Ligne {$product->id} : quantité {$product->quantity}, mouvements {$sum}");
        }
    }
}
