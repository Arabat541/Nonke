<?php

namespace Tests\Feature;

use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Models\Device;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class StockScopingTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shopA;

    private Shop $shopB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->shopA = Shop::factory()->create();
        $this->shopB = Shop::factory()->create();
    }

    private function movementFor(Device $device): StockMovement
    {
        return StockMovement::create([
            'shop_id' => $device->shop_id,
            'item_type' => 'device',
            'item_id' => $device->id,
            'type' => MovementType::Achat,
            'quantity' => 1,
            'unit_cost' => $device->acquisition_cost,
        ]);
    }

    public function test_un_vendeur_ne_voit_que_le_stock_de_sa_boutique(): void
    {
        foreach ([$this->shopA, $this->shopB] as $shop) {
            $device = Device::factory()->for($shop)->create();
            Product::factory()->for($shop)->create();
            Purchase::factory()->for($shop)->create();
            $this->movementFor($device);
        }

        $this->actingAs(User::factory()->vendeur($this->shopA)->create());

        $this->assertSame(1, Device::count());
        $this->assertSame(1, Product::count());
        $this->assertSame(1, Purchase::count());
        $this->assertSame(1, StockMovement::count());
        $this->assertSame($this->shopA->id, Device::first()->shop_id);
    }

    public function test_un_mouvement_ne_se_modifie_pas(): void
    {
        $movement = $this->movementFor(Device::factory()->for($this->shopA)->create());

        $this->expectException(LogicException::class);
        $movement->update(['quantity' => 5]);
    }

    public function test_un_mouvement_ne_se_supprime_pas(): void
    {
        $movement = $this->movementFor(Device::factory()->for($this->shopA)->create());

        $this->expectException(LogicException::class);
        $movement->delete();
    }

    public function test_un_gerant_ne_change_pas_la_boutique_d_un_appareil_sans_move_to_shop(): void
    {
        $device = Device::factory()->for($this->shopA)->create();
        $this->actingAs(User::factory()->gerant($this->shopA)->create());

        $device->update(['shop_id' => $this->shopB->id, 'color' => 'Noir']);

        $this->assertSame($this->shopA->id, $device->fresh()->shop_id);
        $this->assertSame('Noir', $device->fresh()->color);
    }

    public function test_move_to_shop_autorise_le_changement_une_seule_fois(): void
    {
        $device = Device::factory()->for($this->shopA)->create();
        $this->actingAs(User::factory()->gerant($this->shopB)->create());

        $device->moveToShop($this->shopB->id)->save();
        $this->assertSame($this->shopB->id, Device::withoutGlobalScopes()->find($device->id)->shop_id);

        $device->update(['shop_id' => $this->shopA->id]);
        $this->assertSame($this->shopB->id, Device::withoutGlobalScopes()->find($device->id)->shop_id);
    }

    public function test_imei_unique_en_base(): void
    {
        Device::factory()->for($this->shopA)->create(['imei' => '490154203237518']);

        $this->expectException(QueryException::class);
        Device::factory()->for($this->shopB)->create(['imei' => '490154203237518']);
    }

    public function test_prix_de_revient_et_vendable(): void
    {
        $device = Device::factory()->for($this->shopA)->make([
            'acquisition_cost' => 100000, 'repair_cost' => 5000, 'sale_price' => null,
            'status' => DeviceStatus::EnStock, 'condition' => DeviceCondition::Occasion,
        ]);

        $this->assertSame(105000, $device->costPrice());
        $this->assertFalse($device->isSellable());

        $device->sale_price = 130000;
        $this->assertTrue($device->isSellable());

        $device->status = DeviceStatus::PretAVendre;
        $this->assertTrue($device->isSellable());

        $device->status = DeviceStatus::Vendu;
        $this->assertFalse($device->isSellable());

        $device->status = DeviceStatus::AReparer;
        $this->assertFalse($device->isSellable());
    }

    public function test_statut_de_verrouillage_par_defaut(): void
    {
        $device = Device::factory()->for($this->shopA)->create();

        $this->assertSame('aucun', $device->fresh()->lock_status);
    }

    public function test_seuil_d_alerte(): void
    {
        $product = Product::factory()->for($this->shopA)->make(['quantity' => 3, 'alert_threshold' => 3]);
        $this->assertTrue($product->isBelowThreshold());

        $product->quantity = 4;
        $this->assertFalse($product->isBelowThreshold());

        $product->alert_threshold = 0;
        $product->quantity = 0;
        $this->assertFalse($product->isBelowThreshold());
    }
}
