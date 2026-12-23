<?php

namespace Tests\Feature;

use App\Actions\Stock\RecordPurchase;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductSheetTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    private User $patron;

    private User $gerant;

    private User $vendeur;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->shop = Shop::factory()->create();
        $this->patron = User::factory()->patron()->create();
        $this->gerant = User::factory()->gerant($this->shop)->create();
        $this->vendeur = User::factory()->vendeur($this->shop)->create();

        $accessory = Accessory::factory()->create(['name' => 'Chargeur 25 W']);
        $this->actingAs($this->patron);
        foreach ([[10, 1500, 'Grossiste Adjamé'], [10, 1800, 'Grossiste Treichville']] as [$qty, $cost, $supplier]) {
            app(RecordPurchase::class)->handle($this->patron, [
                'shop_id' => $this->shop->id, 'supplier_id' => Supplier::factory()->create(['name' => $supplier])->id, 'invoice_number' => null, 'purchased_on' => '2026-12-19',
                'idempotency_key' => (string) Str::uuid(),
                'accessories' => [['accessory_id' => $accessory->id, 'quantity' => $qty, 'unit_cost' => $cost]],
            ]);
        }
        $this->product = Product::withoutGlobalScopes()->firstOrFail();
    }

    public function test_le_gerant_fixe_prix_et_seuil(): void
    {
        $this->actingAs($this->gerant)
            ->patch("/stock/accessoires/{$this->product->id}", ['sale_price' => 3000, 'alert_threshold' => 5])
            ->assertRedirect();

        $this->assertSame(3000, $this->product->fresh()->sale_price);
        $this->assertSame(5, $this->product->fresh()->alert_threshold);
        $log = Activity::where('log_name', 'prix')->firstOrFail();
        $this->assertSame($this->shop->id, $log->shop_id);
        $this->assertSame(3000, $log->properties['attributes']['sale_price']);
    }

    public function test_le_vendeur_ne_peut_pas(): void
    {
        $this->actingAs($this->vendeur)
            ->patch("/stock/accessoires/{$this->product->id}", ['sale_price' => 3000, 'alert_threshold' => 5])
            ->assertForbidden();

        $this->get("/stock/accessoires/{$this->product->id}")->assertOk()->assertDontSee('name="sale_price"', false);
    }

    public function test_historique_accessoire_montre_les_achats(): void
    {
        $this->actingAs($this->gerant)->get("/stock/accessoires/{$this->product->id}")
            ->assertOk()
            ->assertSee('Chargeur 25 W')
            ->assertSee('Grossiste Adjamé')
            ->assertSee('Grossiste Treichville')
            ->assertSeeText('20 en stock')
            ->assertDontSee(fcfa(1650));

        $this->actingAs($this->patron)->get("/stock/accessoires/{$this->product->id}")->assertSee(fcfa(1650));
    }

    public function test_prix_sous_le_cout_moyen_demande_confirmation(): void
    {
        $this->actingAs($this->gerant)
            ->patch("/stock/accessoires/{$this->product->id}", ['sale_price' => 1000, 'alert_threshold' => 0])
            ->assertSessionHasErrors('sale_price');
        $this->assertNull($this->product->fresh()->sale_price);

        $this->patch("/stock/accessoires/{$this->product->id}", ['sale_price' => 1000, 'alert_threshold' => 0, 'confirm_below_cost' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1000, $this->product->fresh()->sale_price);
    }

    public function test_une_ligne_d_une_autre_boutique_est_introuvable(): void
    {
        $other = User::factory()->gerant(Shop::factory()->create())->create();

        $this->actingAs($other)->get("/stock/accessoires/{$this->product->id}")->assertNotFound();
    }
}
