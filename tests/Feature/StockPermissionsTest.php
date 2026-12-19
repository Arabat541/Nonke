<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StockPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;

    private User $gerant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::factory()->create();
        $this->patron = User::factory()->patron()->create();
        $this->gerant = User::factory()->gerant($shop)->create();
    }

    public function test_le_droit_achat_existe_et_n_est_pas_donne_par_defaut(): void
    {
        $vendeur = User::factory()->vendeur($this->gerant->shop)->create();

        $this->assertTrue(Permission::where('name', 'stock.acheter')->exists());
        $this->assertFalse($this->gerant->can('stock.acheter'));
        $this->assertFalse($vendeur->can('stock.acheter'));
        $this->assertTrue($this->patron->can('stock.acheter'));
    }

    public function test_le_patron_ouvre_le_droit_achat_a_un_gerant(): void
    {
        $this->actingAs($this->patron)
            ->put("/utilisateurs/{$this->gerant->id}/droits", ['permissions' => ['ventes.vendre', 'stock.acheter']])
            ->assertRedirect();

        $this->assertTrue($this->gerant->fresh()->can('stock.acheter'));
    }

    public function test_le_prix_neuf_ne_peut_pas_etre_donne_a_un_gerant(): void
    {
        $this->actingAs($this->patron)
            ->put("/utilisateurs/{$this->gerant->id}/droits", ['permissions' => ['ventes.vendre', 'prix.fixer_neuf']])
            ->assertRedirect();

        $this->assertFalse($this->gerant->fresh()->can('prix.fixer_neuf'));
        $this->assertTrue($this->gerant->fresh()->can('ventes.vendre'));

        $this->get("/utilisateurs/{$this->gerant->id}/droits")
            ->assertOk()
            ->assertDontSee('value="prix.fixer_neuf"', false)
            ->assertSee('réservé au patron');
    }
}
