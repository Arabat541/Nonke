<?php

namespace Tests\Feature;

use App\Models\Accessory;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ShopContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseScreenTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shopA;

    private Shop $shopB;

    private User $patron;

    private User $gerant;

    private User $vendeur;

    private PhoneModel $a15;

    private Accessory $chargeur;

    private Supplier $grossiste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->shopA = Shop::factory()->create();
        $this->shopB = Shop::factory()->create();
        $this->patron = User::factory()->patron()->create();
        $this->gerant = User::factory()->gerant($this->shopA)->create();
        $this->gerant->givePermissionTo('stock.acheter');
        $this->vendeur = User::factory()->vendeur($this->shopA)->create();
        $this->a15 = PhoneModel::factory()->create(['brand' => 'Samsung', 'name' => 'Galaxy A15']);
        $this->chargeur = Accessory::factory()->create(['name' => 'Chargeur 25 W']);
        $this->grossiste = Supplier::factory()->create(['name' => 'Grossiste Adjamé']);
    }

    private function payload(array $overrides = []): array
    {
        return [
            'supplier_id' => $this->grossiste->id,
            'invoice_number' => 'F-001',
            'purchased_on' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
            'devices' => [[
                'phone_model_id' => $this->a15->id, 'imei' => '490154203237518', 'condition' => 'occasion',
                'acquisition_cost' => '95000', 'sale_price' => '', 'storage' => '128 Go', 'color' => 'Noir',
            ]],
            'accessories' => [['accessory_id' => $this->chargeur->id, 'quantity' => '10', 'unit_cost' => '1500', 'sale_price' => '']],
            ...$overrides,
        ];
    }

    public function test_un_vendeur_sans_droit_n_a_pas_acces(): void
    {
        $this->actingAs($this->vendeur)->get('/arrivages/nouveau')->assertForbidden();
        $this->actingAs($this->vendeur)->post('/arrivages', $this->payload())->assertForbidden();
        $this->assertSame(0, Purchase::count());
    }

    public function test_le_gerant_avec_droit_enregistre_un_arrivage(): void
    {
        $this->actingAs($this->gerant)->get('/arrivages/nouveau')->assertOk()->assertSee('Nouvelle facture');

        $response = $this->post('/arrivages', $this->payload(['shop_id' => $this->shopB->id]));

        $purchase = Purchase::firstOrFail();
        $response->assertRedirect(route('arrivages.show', $purchase))->assertSessionHas('status', 'Facture enregistrée.');
        $this->assertSame($this->shopA->id, $purchase->shop_id);
        $device = Device::firstOrFail();
        $this->assertSame('128 Go', $device->storage);
        $this->assertSame(95000, $device->acquisition_cost);
    }

    public function test_le_patron_en_vue_toutes_doit_choisir_la_boutique(): void
    {
        $this->actingAs($this->patron)->post('/arrivages', $this->payload())->assertSessionHasErrors('shop_id');
        $this->assertSame(0, Purchase::count());

        $this->post('/arrivages', $this->payload(['shop_id' => $this->shopB->id]))->assertSessionHasNoErrors();
        $this->assertSame($this->shopB->id, Purchase::withoutGlobalScopes()->firstOrFail()->shop_id);
    }

    public function test_le_patron_dans_une_boutique_y_enregistre_l_arrivage(): void
    {
        $this->actingAs($this->patron)->withSession([ShopContext::SESSION_KEY => $this->shopB->id])
            ->post('/arrivages', $this->payload())->assertSessionHasNoErrors();

        $this->assertSame($this->shopB->id, Purchase::withoutGlobalScopes()->firstOrFail()->shop_id);
    }

    public function test_un_arrivage_vide_est_refuse(): void
    {
        $this->actingAs($this->gerant)->post('/arrivages', $this->payload(['devices' => [], 'accessories' => []]))
            ->assertSessionHasErrors(['lines' => 'Ajoutez au moins un téléphone ou un accessoire.']);
    }

    public function test_un_double_envoi_redirige_vers_le_meme_arrivage(): void
    {
        $payload = $this->payload();
        $this->actingAs($this->gerant)->post('/arrivages', $payload);
        $purchase = Purchase::firstOrFail();

        $this->post('/arrivages', $payload)->assertRedirect(route('arrivages.show', $purchase));
        $this->assertSame(1, Purchase::count());
        $this->assertSame(1, Device::count());
    }

    public function test_avertissement_luhn_apres_enregistrement(): void
    {
        $payload = $this->payload();
        $payload['devices'][0]['imei'] = '490154203237519';

        $this->actingAs($this->gerant)->post('/arrivages', $payload)
            ->assertSessionHas('warning', fn (string $w) => str_contains($w, '490154203237519'));
    }

    public function test_erreur_imei_affichee_sur_la_ligne(): void
    {
        $payload = $this->payload();
        $payload['devices'][0]['imei'] = '1234';

        $this->actingAs($this->gerant)->post('/arrivages', $payload)
            ->assertSessionHasErrors(['devices.0.imei' => "L'IMEI doit compter 15 chiffres."]);
        $this->assertSame(0, Purchase::count());
    }

    public function test_un_modele_archive_est_refuse(): void
    {
        $this->a15->update(['is_active' => false]);

        $this->actingAs($this->gerant)->post('/arrivages', $this->payload())->assertSessionHasErrors('devices.0.phone_model_id');
    }

    public function test_prix_suggere_json(): void
    {
        Device::factory()->for($this->shopA)->create(['phone_model_id' => $this->a15->id, 'sale_price' => 85000]);
        Device::factory()->for($this->shopB)->create(['phone_model_id' => $this->a15->id, 'sale_price' => 70000]);

        $this->actingAs($this->gerant)
            ->getJson("/stock/prix-suggere?phone_model_id={$this->a15->id}&condition=occasion")
            ->assertOk()->assertExactJson(['price' => 85000]);
    }

    public function test_le_gerant_ne_peut_pas_lire_le_prix_suggere_d_une_autre_boutique(): void
    {
        Device::factory()->for($this->shopB)->create(['phone_model_id' => $this->a15->id, 'sale_price' => 70000]);

        $this->actingAs($this->gerant)
            ->getJson("/stock/prix-suggere?phone_model_id={$this->a15->id}&condition=occasion&shop_id={$this->shopB->id}")
            ->assertExactJson(['price' => null]);
    }

    public function test_le_gerant_ne_voit_pas_le_champ_prix_neuf(): void
    {
        $this->actingAs($this->gerant)->get('/arrivages/nouveau')
            ->assertSee('"canPriceNew":false', false)
            ->assertSee('"canPriceUsed":true', false);

        $this->actingAs($this->patron)->get('/arrivages/nouveau')
            ->assertSee('"canPriceNew":true', false);
    }

    public function test_la_page_arrivage_ne_montre_pas_les_couts_au_gerant(): void
    {
        $this->actingAs($this->gerant)->post('/arrivages', $this->payload());
        $purchase = Purchase::firstOrFail();

        $this->get(route('arrivages.show', $purchase))
            ->assertOk()
            ->assertSee('490154203237518')
            ->assertSee('Chargeur 25 W')
            ->assertDontSee(fcfa(95000))
            ->assertDontSee(fcfa(1500));

        $this->actingAs($this->patron)->get(route('arrivages.show', $purchase))
            ->assertSee(fcfa(95000))
            ->assertSee(fcfa(110000)); // 95 000 + 10 × 1 500
    }

    public function test_un_arrivage_d_une_autre_boutique_est_introuvable(): void
    {
        $this->actingAs($this->gerant)->post('/arrivages', $this->payload());
        $purchase = Purchase::firstOrFail();

        $this->actingAs(User::factory()->gerant($this->shopB)->create())
            ->get(route('arrivages.show', $purchase))->assertNotFound();
    }

    public function test_le_jeton_est_garde_avec_le_brouillon(): void
    {
        // Le jeton part dans la configuration du formulaire, que le brouillon du navigateur enregistre,
        // et le champ caché suit la valeur d'Alpine (un brouillon repris garde son jeton).
        $html = $this->actingAs($this->gerant)->get('/arrivages/nouveau')->getContent();

        $this->assertMatchesRegularExpression('/"idempotencyKey":"[0-9a-f-]{36}"/', $html);
        $this->assertStringContainsString('name="idempotency_key" :value="idempotencyKey"', $html);
    }

    public function test_apres_une_erreur_le_formulaire_garde_le_meme_jeton(): void
    {
        $payload = $this->payload();
        $payload['devices'][0]['imei'] = '1234';
        $this->actingAs($this->gerant)->from('/arrivages/nouveau')->post('/arrivages', $payload);

        $this->get('/arrivages/nouveau')->assertSee('"idempotencyKey":"'.$payload['idempotency_key'].'"', false);
    }

    public function test_un_montant_a_virgule_est_refuse_et_non_multiplie(): void
    {
        $payload = $this->payload();
        $payload['devices'][0]['acquisition_cost'] = '95000.5';
        $payload['accessories'][0]['unit_cost'] = '-5';

        $this->actingAs($this->gerant)->post('/arrivages', $payload)
            ->assertSessionHasErrors(['devices.0.acquisition_cost', 'accessories.0.unit_cost']);
        $this->assertSame(0, Purchase::count());
    }

    public function test_un_montant_avec_espaces_est_accepte(): void
    {
        $payload = $this->payload();
        $payload['devices'][0]['acquisition_cost'] = '95 000';
        $payload['accessories'][0]['unit_cost'] = "1\u{00A0}500";

        $this->actingAs($this->gerant)->post('/arrivages', $payload)->assertSessionHasNoErrors();
        $this->assertSame(95000, Device::firstOrFail()->acquisition_cost);
    }
}
