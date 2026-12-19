<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Shop $a;

    private Shop $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->a = Shop::factory()->create(['name' => 'Nonké', 'city' => 'Abengourou']);
        $this->b = Shop::factory()->create(['name' => 'Nonké', 'city' => 'Bondoukou']);
    }

    public function test_le_vendeur_voit_le_nom_de_sa_boutique_et_pas_le_selecteur(): void
    {
        $this->actingAs(User::factory()->vendeur($this->a)->create())
            ->get('/')
            ->assertOk()
            ->assertSee('Abengourou')
            ->assertDontSee('Bondoukou')
            ->assertDontSee('name="shop_id"', false);
    }

    public function test_le_patron_voit_le_selecteur_et_toutes_les_boutiques_actives(): void
    {
        Shop::factory()->archived()->create(['city' => 'Korhogo']);

        $this->actingAs(User::factory()->patron()->create())
            ->get('/')
            ->assertOk()
            ->assertSee('name="shop_id"', false)
            ->assertSee('Toutes les boutiques')
            ->assertSee('Abengourou')
            ->assertSee('Bondoukou')
            ->assertDontSee('Korhogo');
    }

    public function test_le_patron_change_de_boutique_consultee(): void
    {
        $patron = User::factory()->patron()->create();

        $this->actingAs($patron)
            ->post('/boutique-consultee', ['shop_id' => $this->b->id])
            ->assertRedirect();

        $this->assertSame($this->b->id, session('selected_shop_id'));
        $this->get('/')->assertSee('Nonké Bondoukou');
        $this->assertTrue(Activity::withoutGlobalScopes()->where('log_name', 'contexte')->exists());

        $this->post('/boutique-consultee', ['shop_id' => ''])->assertRedirect();
        $this->assertNull(session('selected_shop_id'));
    }

    public function test_un_vendeur_qui_poste_le_selecteur_recoit_403(): void
    {
        $this->actingAs(User::factory()->vendeur($this->a)->create())
            ->post('/boutique-consultee', ['shop_id' => $this->b->id])
            ->assertForbidden();
    }

    public function test_le_menu_du_vendeur_ne_montre_pas_les_ecrans_du_patron(): void
    {
        $this->actingAs(User::factory()->vendeur($this->a)->create())
            ->get('/')
            ->assertDontSee('Journal')
            ->assertDontSee('Comptes');
    }
}
