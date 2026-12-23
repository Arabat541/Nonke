<?php

namespace Tests\Feature;

use App\Models\Accessory;
use App\Models\Activity;
use App\Models\PhoneModel;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;

    private User $gerant;

    private User $vendeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::factory()->create();
        $this->patron = User::factory()->patron()->create();
        $this->gerant = User::factory()->gerant($shop)->create();
        $this->vendeur = User::factory()->vendeur($shop)->create();
    }

    private function model(array $overrides = []): array
    {
        return ['brand' => 'Samsung', 'name' => 'Galaxy A15', 'category' => 'telephone', ...$overrides];
    }

    public function test_le_patron_cree_un_modele(): void
    {
        $this->actingAs($this->patron)->post('/catalogue/modeles', $this->model())
            ->assertRedirect('/catalogue');

        $model = PhoneModel::firstOrFail();
        $this->assertSame('Samsung Galaxy A15', $model->label());
        $activity = Activity::where('log_name', 'catalogue')->firstOrFail();
        $this->assertNull($activity->shop_id);
    }

    public function test_un_nom_proche_demande_confirmation(): void
    {
        PhoneModel::factory()->create($this->model());

        $this->actingAs($this->patron)->post('/catalogue/modeles', $this->model(['name' => 'Galaxi A15']))
            ->assertSessionHasErrors(['name' => 'Un modèle proche existe déjà : Galaxy A15. Confirmez pour créer quand même.']);
        $this->assertSame(1, PhoneModel::count());

        $this->post('/catalogue/modeles', $this->model(['name' => 'Galaxi A15', 'confirm_similar' => '1']))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, PhoneModel::count());
    }

    public function test_un_nom_proche_d_une_autre_marque_ne_gene_pas(): void
    {
        PhoneModel::factory()->create($this->model());

        $this->actingAs($this->patron)->post('/catalogue/modeles', $this->model(['brand' => 'Tecno']))
            ->assertSessionHasNoErrors();
    }

    public function test_doublon_exact_refuse(): void
    {
        PhoneModel::factory()->create($this->model());

        $this->actingAs($this->patron)->post('/catalogue/modeles', $this->model(['confirm_similar' => '1']))
            ->assertSessionHasErrors('name');
        $this->assertSame(1, PhoneModel::count());
    }

    public function test_un_gerant_avec_droit_achat_cree_un_modele_en_json(): void
    {
        $this->gerant->givePermissionTo('stock.acheter');

        $this->actingAs($this->gerant)->postJson('/catalogue/modeles', $this->model())
            ->assertCreated()
            ->assertJson(['label' => 'Samsung Galaxy A15']);
    }

    public function test_la_creation_json_renvoie_l_avertissement_de_nom_proche(): void
    {
        PhoneModel::factory()->create($this->model());

        $this->actingAs($this->patron)->postJson('/catalogue/modeles', $this->model(['name' => 'Galaxi A15']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_un_vendeur_sans_droit_ne_cree_rien(): void
    {
        // Qui vend peut ajouter le modèle d'un téléphone repris en troc (TradeInScreenTest) ; sans ce droit, rien.
        $this->vendeur->revokePermissionTo('ventes.vendre');
        $this->gerant->revokePermissionTo('ventes.vendre');
        $this->actingAs($this->vendeur)->post('/catalogue/modeles', $this->model())->assertForbidden();
        $this->actingAs($this->gerant)->post('/catalogue/modeles', $this->model())->assertForbidden();
        $this->actingAs($this->gerant)->get('/catalogue')->assertForbidden();
        $this->assertSame(0, PhoneModel::count());
    }

    public function test_un_gerant_avec_droit_achat_ne_modifie_pas_le_catalogue(): void
    {
        $this->gerant->givePermissionTo('stock.acheter');
        $model = PhoneModel::factory()->create();

        $this->actingAs($this->gerant)->put("/catalogue/modeles/{$model->id}", $this->model())->assertForbidden();
        $this->actingAs($this->gerant)->patch("/catalogue/modeles/{$model->id}/archiver")->assertForbidden();
    }

    public function test_le_patron_modifie_et_archive_un_modele(): void
    {
        $model = PhoneModel::factory()->create($this->model());

        $this->actingAs($this->patron)->put("/catalogue/modeles/{$model->id}", $this->model(['name' => 'Galaxy A15 5G']))
            ->assertRedirect('/catalogue');
        $this->assertSame('Galaxy A15 5G', $model->fresh()->name);

        $this->patch("/catalogue/modeles/{$model->id}/archiver")->assertRedirect();
        $this->assertFalse($model->fresh()->is_active);
        $this->assertSame(0, PhoneModel::active()->count());

        $this->patch("/catalogue/modeles/{$model->id}/reactiver");
        $this->assertTrue($model->fresh()->is_active);
    }

    public function test_modifier_un_modele_sans_changer_son_nom_ne_demande_pas_confirmation(): void
    {
        $model = PhoneModel::factory()->create($this->model());

        $this->actingAs($this->patron)->put("/catalogue/modeles/{$model->id}", $this->model(['category' => 'tablette']))
            ->assertSessionHasNoErrors();
        $this->assertSame('tablette', $model->fresh()->category);
    }

    public function test_la_page_catalogue_liste_modeles_et_accessoires(): void
    {
        PhoneModel::factory()->create($this->model());
        Accessory::factory()->create(['name' => 'Chargeur rapide 25 W']);

        $this->actingAs($this->patron)->get('/catalogue')
            ->assertOk()
            ->assertSee('Samsung Galaxy A15')
            ->assertSee('Chargeur rapide 25 W');
    }

    public function test_le_patron_cree_un_accessoire_et_un_nom_proche_demande_confirmation(): void
    {
        $this->actingAs($this->patron)->post('/catalogue/accessoires', ['name' => 'Chargeur rapide 25 W', 'category' => 'Chargeur'])
            ->assertRedirect('/catalogue');

        $this->post('/catalogue/accessoires', ['name' => 'Chargeur rapide 25W', 'category' => 'Chargeur'])
            ->assertSessionHasErrors(['name' => 'Un accessoire proche existe déjà : Chargeur rapide 25 W. Confirmez pour créer quand même.']);

        $this->assertSame(1, Accessory::count());
    }

    public function test_un_gerant_avec_droit_achat_cree_un_accessoire_en_json(): void
    {
        $this->gerant->givePermissionTo('stock.acheter');

        $this->actingAs($this->gerant)->postJson('/catalogue/accessoires', ['name' => 'Écouteurs filaires'])
            ->assertCreated()
            ->assertJson(['label' => 'Écouteurs filaires']);
    }
}
