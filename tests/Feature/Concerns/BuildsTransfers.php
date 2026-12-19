<?php

namespace Tests\Feature\Concerns;

use App\Actions\Stock\SendTransfer;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;

/**
 * Trois boutiques (A envoie, B reçoit, C tierce), leurs gérants, un patron, et un stock de départ cohérent
 * (chaque quantité d'accessoire égale à la somme de ses mouvements).
 */
trait BuildsTransfers
{
    protected Shop $a;

    protected Shop $b;

    protected Shop $c;

    protected User $patron;

    protected User $gerantA;

    protected User $gerantB;

    protected User $gerantC;

    protected function setUpShops(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->a = Shop::factory()->create(['receipt_prefix' => 'ABG', 'city' => 'Ville Alpha']);
        $this->b = Shop::factory()->create(['receipt_prefix' => 'BBB', 'city' => 'Ville Beta']);
        $this->c = Shop::factory()->create(['receipt_prefix' => 'CCC', 'city' => 'Ville Gamma']);
        $this->patron = User::factory()->patron()->create();
        $this->gerantA = User::factory()->gerant($this->a)->create();
        $this->gerantB = User::factory()->gerant($this->b)->create();
        $this->gerantC = User::factory()->gerant($this->c)->create();
    }

    protected function deviceIn(Shop $shop, array $attributes = []): Device
    {
        return Device::factory()->for($shop)->create($attributes + ['status' => DeviceStatus::EnStock, 'sale_price' => 120000]);
    }

    protected function productIn(Shop $shop, Accessory $accessory, int $quantity = 10, int $cost = 1500, ?int $price = 3000): Product
    {
        $product = Product::factory()->for($shop)->create([
            'accessory_id' => $accessory->id, 'quantity' => $quantity, 'average_cost' => $cost, 'sale_price' => $price,
        ]);
        StockMovement::create([
            'shop_id' => $shop->id, 'item_type' => 'product', 'item_id' => $product->id,
            'type' => MovementType::Achat, 'quantity' => $quantity, 'unit_cost' => $cost,
        ]);

        return $product;
    }

    /** Envoi par le gérant de A (ou l'acteur donné). */
    protected function send(array $imeis = [], array $accessories = [], ?User $actor = null, ?Shop $to = null, ?string $key = null): StockTransfer
    {
        $actor ??= $this->gerantA;
        $this->actingAs($actor);
        app()->forgetScopedInstances();

        return app(SendTransfer::class)->handle($actor, [
            'from_shop_id' => $this->a->id,
            'to_shop_id' => ($to ?? $this->b)->id,
            'idempotency_key' => $key ?? (string) Str::uuid(),
            'note' => null,
            'imeis' => $imeis,
            'accessories' => $accessories,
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
