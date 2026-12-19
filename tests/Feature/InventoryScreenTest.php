<?php

namespace Tests\Feature;

use App\Enums\DeviceStatus;
use App\Enums\InventoryStatus;
use App\Models\Accessory;
use App\Models\Inventory;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTransfers;
use Tests\TestCase;

class InventoryScreenTest extends TestCase
{
    use BuildsTransfers, RefreshDatabase;

    private Accessory $chargeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShops();
        $this->chargeur = Accessory::factory()->create(['name' => 'Chargeur USB-C']);
    }

    private function openAsGerantB(): Inventory
    {
        $this->actingAs($this->gerantB)->post('/inventaires')->assertRedirect();

        return Inventory::withoutGlobalScopes()->where('shop_id', $this->b->id)->sole();
    }

    public function test_le_vendeur_n_a_pas_acces(): void
    {
        $vendeur = User::factory()->vendeur($this->b)->create();

        $this->actingAs($vendeur)->get('/inventaires')->assertForbidden();
        $this->post('/inventaires')->assertForbidden();
        $this->assertNotContains('inventaires.index', array_column(Navigation::for($vendeur), 'route'));
        $this->assertContains('inventaires.index', array_column(Navigation::for($this->gerantB), 'route'));
    }

    public function test_ouverture_puis_reprise_du_comptage(): void
    {
        $inventory = $this->openAsGerantB();

        $this->assertSame(InventoryStatus::Ouvert, $inventory->status);
        $this->get('/inventaires')->assertSee('Reprendre le comptage');
        $this->get("/inventaires/{$inventory->id}/comptage")->assertOk();
    }

    public function test_le_patron_en_vue_toutes_choisit_la_boutique(): void
    {
        $this->actingAs($this->patron)->post('/inventaires')->assertSessionHasErrors('shop_id');
        $this->post('/inventaires', ['shop_id' => $this->b->id])->assertRedirect();

        $this->assertSame(1, Inventory::withoutGlobalScopes()->where('shop_id', $this->b->id)->count());
    }

    public function test_comptage_a_l_aveugle(): void
    {
        $this->productIn($this->b, $this->chargeur, 4321);
        $inventory = $this->openAsGerantB();

        $this->get("/inventaires/{$inventory->id}/comptage")
            ->assertOk()->assertSee('Chargeur USB-C')->assertDontSee('4321')->assertDontSee('4 321');
    }

    public function test_scan_et_comptage_enregistres_en_json(): void
    {
        $device = $this->deviceIn($this->b);
        $inventory = $this->openAsGerantB();

        $this->postJson("/inventaires/{$inventory->id}/scans", ['imei' => $device->imei])->assertOk()->assertJsonPath('imei', $device->imei);
        $this->postJson("/inventaires/{$inventory->id}/scans", ['imei' => '12'])->assertUnprocessable();
        $this->postJson("/inventaires/{$inventory->id}/comptes", ['accessory_id' => $this->chargeur->id, 'counted' => 4])->assertOk();
        $this->postJson("/inventaires/{$inventory->id}/comptes", ['accessory_id' => $this->chargeur->id, 'counted' => -1])->assertUnprocessable();
        $this->deleteJson("/inventaires/{$inventory->id}/scans", ['imei' => $device->imei])->assertOk();

        $this->assertSame(0, $inventory->scans()->count());
        $this->assertSame(4, $inventory->counts()->sole()->counted_quantity);
    }

    public function test_revue_montre_les_ecarts(): void
    {
        $missing = $this->deviceIn($this->b);
        $this->productIn($this->b, $this->chargeur, 10);
        $inventory = $this->openAsGerantB();
        $this->postJson("/inventaires/{$inventory->id}/comptes", ['accessory_id' => $this->chargeur->id, 'counted' => 8]);

        $this->get("/inventaires/{$inventory->id}/revue")
            ->assertOk()->assertSee($missing->imei)->assertSee('sera marqué perdu')->assertSee('Chargeur USB-C')->assertSee('−2');
    }

    public function test_validation_depuis_l_ecran_avec_motifs(): void
    {
        $product = $this->productIn($this->b, $this->chargeur, 10);
        $inventory = $this->openAsGerantB();
        $this->postJson("/inventaires/{$inventory->id}/comptes", ['accessory_id' => $this->chargeur->id, 'counted' => 8]);

        $this->post("/inventaires/{$inventory->id}/valider", ['reasons' => [$this->chargeur->id => '']])
            ->assertSessionHasErrors("reasons.{$this->chargeur->id}");
        $this->post("/inventaires/{$inventory->id}/valider", ['reasons' => [$this->chargeur->id => 'casse']])
            ->assertRedirect("/inventaires/{$inventory->id}");

        $this->assertSame(8, $product->fresh()->quantity);
        $this->assertSame(InventoryStatus::Valide, $inventory->fresh()->status);
    }

    public function test_annulation_depuis_l_ecran(): void
    {
        $inventory = $this->openAsGerantB();

        $this->patch("/inventaires/{$inventory->id}/annuler")->assertRedirect('/inventaires');
        $this->assertSame(InventoryStatus::Annule, $inventory->fresh()->status);
    }

    public function test_resultat_visible_du_patron_avec_articles_sous_le_seuil(): void
    {
        $product = $this->productIn($this->b, $this->chargeur, 10, 1250);
        $product->update(['alert_threshold' => 9]);
        $lost = $this->deviceIn($this->b);
        $inventory = $this->openAsGerantB();
        $this->postJson("/inventaires/{$inventory->id}/comptes", ['accessory_id' => $this->chargeur->id, 'counted' => 8, 'reason' => 'casse']);
        $this->post("/inventaires/{$inventory->id}/valider", ['reasons' => [$this->chargeur->id => 'casse']]);

        $this->actingAs($this->patron)->get('/inventaires')->assertSee($this->b->displayName());
        $this->get("/inventaires/{$inventory->id}")->assertOk()
            ->assertSee('Sous le seuil d\'alerte', false)->assertSee('Chargeur USB-C')->assertSee('casse')
            ->assertSee($lost->imei)->assertSee(fcfa(2500));
        $this->actingAs($this->gerantB)->get("/inventaires/{$inventory->id}")->assertOk()->assertDontSee(fcfa(2500));
        $this->assertSame(DeviceStatus::Perdu, $lost->fresh()->status);
    }

    public function test_gerant_b_ne_voit_pas_les_inventaires_de_a(): void
    {
        $this->actingAs($this->patron);
        $inventory = Inventory::factory()->create(['shop_id' => $this->a->id]);

        $this->actingAs($this->gerantB)->get("/inventaires/{$inventory->id}")->assertNotFound();
        $this->get("/inventaires/{$inventory->id}/comptage")->assertNotFound();
    }
}
