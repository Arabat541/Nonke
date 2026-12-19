<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\User;
use App\Support\Phone;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    use RefreshDatabase;

    private Shop $a;

    private Shop $b;

    private User $vendeurA;

    private User $vendeurB;

    private User $patron;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->a = Shop::factory()->create();
        $this->b = Shop::factory()->create();
        $this->vendeurA = User::factory()->vendeur($this->a)->create();
        $this->vendeurB = User::factory()->vendeur($this->b)->create();
        $this->patron = User::factory()->patron()->create();
    }

    public function test_creer_un_client_normalise_le_numero(): void
    {
        $this->actingAs($this->vendeurA)
            ->post('/clients', ['name' => 'Koffi Yao', 'phone' => '07 07 12 34 56'])
            ->assertRedirect();

        $c = Customer::firstOrFail();
        $this->assertSame('0707123456', $c->phone);
        $this->assertSame($this->a->id, $c->origin_shop_id);
    }

    public function test_creation_en_json_pour_la_vente(): void
    {
        $this->actingAs($this->vendeurA)
            ->postJson('/clients', ['name' => 'Koffi Yao', 'phone' => '0707123456'])
            ->assertCreated()
            ->assertJsonPath('phone', '0707123456')
            ->assertJsonPath('phone_formatted', Phone::format('0707123456'))
            ->assertJsonStructure(['id', 'name', 'phone', 'phone_formatted']);
    }

    public function test_numero_deja_utilise_refuse(): void
    {
        Customer::factory()->create(['name' => 'Awa Traoré', 'phone' => '0707123456']);

        $this->actingAs($this->vendeurA)
            ->post('/clients', ['name' => 'Autre', 'phone' => '+225 07 07 12 34 56'])
            ->assertSessionHasErrors(['phone' => 'Ce numéro est déjà celui de Awa Traoré.']);
        $this->assertSame(1, Customer::count());
    }

    public function test_un_client_est_visible_dans_toutes_les_boutiques(): void
    {
        $this->actingAs($this->vendeurA)->post('/clients', ['name' => 'Koffi Yao', 'phone' => '0707123456']);
        $c = Customer::firstOrFail();

        $this->actingAs($this->vendeurB)->get("/clients/{$c->id}")->assertOk()->assertSee('Koffi Yao');
        $this->put("/clients/{$c->id}", ['name' => 'Koffi Y.', 'phone' => '0707123456'])->assertRedirect();
        $this->assertSame('Koffi Y.', $c->fresh()->name);
        $this->assertSame($this->a->id, $c->fresh()->origin_shop_id);
    }

    public function test_recherche_par_numero_ou_nom(): void
    {
        $c = Customer::factory()->create(['name' => 'Koffi Yao', 'phone' => '0707123456']);
        Customer::factory()->archived()->create(['name' => 'Koffi Archivé', 'phone' => '0707999999']);
        Customer::factory()->create(['name' => 'Autre', 'phone' => '0102030405']);

        $this->actingAs($this->vendeurA);
        foreach (['0707', 'koff', '07 07 12'] as $q) {
            $this->getJson('/clients/recherche?q='.urlencode($q))
                ->assertOk()->assertJsonCount(1)
                ->assertJsonPath('0.id', $c->id)
                ->assertJsonPath('0.name', 'Koffi Yao');
        }
        $this->getJson('/clients/recherche?q=')->assertOk()->assertJsonCount(0);
    }

    public function test_seul_le_patron_archive(): void
    {
        $c = Customer::factory()->create();

        $this->actingAs($this->vendeurA)->patch("/clients/{$c->id}/archiver")->assertForbidden();
        $this->assertNull($c->fresh()->archived_at);

        $this->actingAs($this->patron)->patch("/clients/{$c->id}/archiver")->assertRedirect();
        $this->assertNotNull($c->fresh()->archived_at);

        $this->patch("/clients/{$c->id}/reactiver");
        $this->assertNull($c->fresh()->archived_at);
    }

    public function test_modification_journalisee(): void
    {
        $c = Customer::factory()->create(['name' => 'Koffi Yao', 'phone' => '0707123456']);

        $this->actingAs($this->patron)->put("/clients/{$c->id}", ['name' => 'Koffi Y.', 'phone' => '0707123456'])->assertRedirect();

        $log = Activity::where('log_name', 'client')->where('event', 'updated')->firstOrFail();
        $this->assertNull($log->shop_id);
        $this->assertSame('Koffi Yao', $log->properties['old']['name']);
        $this->assertSame('Koffi Y.', $log->properties['attributes']['name']);
    }

    public function test_sans_droit_de_vente_pas_d_acces(): void
    {
        $this->vendeurA->revokePermissionTo('ventes.vendre');

        $this->actingAs($this->vendeurA)->get('/clients')->assertForbidden();
    }

    public function test_la_liste_est_paginee_et_le_menu_propose_clients(): void
    {
        Customer::factory()->count(30)->create();

        $this->actingAs($this->vendeurA)->get('/clients')->assertOk()->assertSee('Clients')
            ->assertViewHas('customers', fn ($p) => $p->count() === 25 && $p->total() === 30);
        $this->get('/clients?page=2')->assertOk()
            ->assertViewHas('customers', fn ($p) => $p->count() === 5 && $p->currentPage() === 2);
    }
}
