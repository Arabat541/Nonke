<?php

namespace Tests\Feature;

use App\Enums\TransferStatus;
use App\Models\Inventory;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\Settings;
use App\Support\ShopContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferScopingTest extends TestCase
{
    use RefreshDatabase;

    private Shop $a;

    private Shop $b;

    private Shop $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        [$this->a, $this->b, $this->c] = Shop::factory()->count(3)->create()->all();
    }

    private function transfer(Shop $from, Shop $to, array $attributes = []): StockTransfer
    {
        return StockTransfer::factory()->create(['from_shop_id' => $from->id, 'to_shop_id' => $to->id] + $attributes);
    }

    public function test_le_gerant_voit_les_transferts_envoyes_et_recus_de_sa_boutique(): void
    {
        $ab = $this->transfer($this->a, $this->b);
        $ca = $this->transfer($this->c, $this->a);
        $bc = $this->transfer($this->b, $this->c);

        $this->actingAs(User::factory()->gerant($this->a)->create());

        $this->assertEqualsCanonicalizing([$ab->id, $ca->id], StockTransfer::pluck('id')->all());
        $this->assertNull(StockTransfer::find($bc->id));
    }

    public function test_le_patron_voit_tout_ou_la_boutique_consultee(): void
    {
        $ab = $this->transfer($this->a, $this->b);
        $this->transfer($this->c, $this->a);
        $bc = $this->transfer($this->b, $this->c);

        $this->actingAs(User::factory()->patron()->create());
        $this->assertSame(3, StockTransfer::count());

        app(ShopContext::class)->select($this->b->id);
        $this->assertEqualsCanonicalizing([$ab->id, $bc->id], StockTransfer::pluck('id')->all());
    }

    public function test_alerte_apres_le_delai_regle(): void
    {
        $this->seed(SettingsSeeder::class);
        $late = $this->transfer($this->a, $this->b, ['sent_at' => now()->subHours(25)]);
        $recent = $this->transfer($this->a, $this->b, ['sent_at' => now()->subHours(23)]);
        $received = $this->transfer($this->a, $this->b, ['sent_at' => now()->subHours(30), 'status' => TransferStatus::Recu]);

        $this->actingAs(User::factory()->patron()->create());

        $this->assertTrue($late->isAlert());
        $this->assertFalse($recent->isAlert());
        $this->assertFalse($received->isAlert());
        $this->assertSame([$late->id], StockTransfer::alert()->pluck('id')->all());

        app(Settings::class)->set('transfert_alerte_heures', 48);
        $this->assertFalse($late->fresh()->isAlert());
        $this->assertSame(0, StockTransfer::alert()->count());
    }

    public function test_un_inventaire_est_propre_a_sa_boutique(): void
    {
        $inventory = Inventory::factory()->create(['shop_id' => $this->a->id]);

        $this->actingAs(User::factory()->gerant($this->b)->create());
        $this->assertNull(Inventory::find($inventory->id));

        $this->actingAs(User::factory()->gerant($this->a)->create());
        app()->forgetScopedInstances();
        $this->assertNotNull(Inventory::find($inventory->id));
    }
}
