<?php

namespace Tests\Feature;

use App\Actions\Stock\RecordPurchase;
use App\Models\Activity;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceSheetTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shopA;

    private Shop $shopB;

    private User $patron;

    private User $gerant;

    private User $vendeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->shopA = Shop::factory()->create();
        $this->shopB = Shop::factory()->create();
        $this->patron = User::factory()->patron()->create();
        $this->gerant = User::factory()->gerant($this->shopA)->create();
        $this->vendeur = User::factory()->vendeur($this->shopA)->create();
    }

    private function purchased(string $condition = 'occasion', int $cost = 95000): Device
    {
        $this->actingAs($this->patron);
        app(RecordPurchase::class)->handle($this->patron, [
            'shop_id' => $this->shopA->id, 'supplier_id' => Supplier::factory()->create(['name' => 'Grossiste Adjamé'])->id, 'invoice_number' => 'F-001',
            'purchased_on' => '2026-12-19', 'idempotency_key' => (string) Str::uuid(),
            'devices' => [['phone_model_id' => PhoneModel::factory()->create(['brand' => 'Samsung', 'name' => 'Galaxy A15'])->id,
                'imei' => '490154203237518', 'condition' => $condition, 'acquisition_cost' => $cost]],
        ]);

        return Device::withoutGlobalScopes()->firstOrFail();
    }

    public function test_fiche_appareil_d_une_autre_boutique_introuvable(): void
    {
        $device = Device::factory()->for($this->shopB)->create();

        $this->actingAs($this->vendeur)->get("/appareils/{$device->id}")->assertNotFound();
        $this->actingAs($this->vendeur)->patch("/appareils/{$device->id}/prix", ['sale_price' => 1000])->assertNotFound();
    }

    public function test_l_historique_montre_l_achat_et_le_changement_de_prix(): void
    {
        $device = $this->purchased();
        $this->actingAs($this->gerant)->patch("/appareils/{$device->id}/prix", ['sale_price' => 130000])->assertRedirect();

        $this->get("/appareils/{$device->id}")
            ->assertOk()
            ->assertSee('Samsung Galaxy A15')
            ->assertSee('490154203237518')
            ->assertSee('Achat')
            ->assertSee('Grossiste Adjamé')
            ->assertSee('Prix de vente')
            ->assertSee(fcfa(130000));
    }

    public function test_seul_le_patron_fixe_le_prix_d_un_neuf(): void
    {
        $device = $this->purchased('neuf');

        $this->actingAs($this->gerant)->patch("/appareils/{$device->id}/prix", ['sale_price' => 150000])->assertForbidden();
        $this->assertNull($device->fresh()->sale_price);

        $this->actingAs($this->patron)->patch("/appareils/{$device->id}/prix", ['sale_price' => 150000])->assertRedirect();
        $this->assertSame(150000, $device->fresh()->sale_price);

        $log = Activity::where('log_name', 'prix')->latest('id')->firstOrFail();
        $this->assertSame($this->shopA->id, $log->shop_id);
        $this->assertSame($this->patron->id, $log->causer_id);
        $this->assertNull($log->properties['old']['sale_price']);
        $this->assertSame(150000, $log->properties['attributes']['sale_price']);
    }

    public function test_le_gerant_fixe_le_prix_d_un_occasion(): void
    {
        $device = $this->purchased();

        $this->actingAs($this->gerant)->patch("/appareils/{$device->id}/prix", ['sale_price' => 130000])->assertRedirect();

        $this->assertSame(130000, $device->fresh()->sale_price);
    }

    public function test_le_vendeur_ne_fixe_jamais_de_prix(): void
    {
        $used = $this->purchased();
        $new = Device::factory()->for($this->shopA)->brandNew()->create();

        $this->actingAs($this->vendeur)->patch("/appareils/{$used->id}/prix", ['sale_price' => 130000])->assertForbidden();
        $this->actingAs($this->vendeur)->patch("/appareils/{$new->id}/prix", ['sale_price' => 130000])->assertForbidden();
        $this->get("/appareils/{$used->id}")->assertDontSee('name="sale_price"', false);
    }

    public function test_prix_sous_le_cout_demande_confirmation_sans_montrer_le_cout(): void
    {
        $device = $this->purchased('occasion', 95000);

        $this->actingAs($this->gerant)->from("/appareils/{$device->id}")
            ->followingRedirects()
            ->patch("/appareils/{$device->id}/prix", ['sale_price' => 90000])
            ->assertSee('Ce prix est inférieur au prix de revient. Confirmez pour l&#039;enregistrer.', false)
            ->assertDontSee(fcfa(95000));
        $this->assertNull($device->fresh()->sale_price);

        $this->patch("/appareils/{$device->id}/prix", ['sale_price' => 90000, 'confirm_below_cost' => '1'])->assertRedirect();
        $this->assertSame(90000, $device->fresh()->sale_price);
    }

    public function test_le_gerant_ne_voit_pas_le_prix_de_revient_sur_la_fiche(): void
    {
        $device = $this->purchased('occasion', 95000);

        $this->actingAs($this->gerant)->get("/appareils/{$device->id}")->assertOk()->assertDontSee(fcfa(95000));
        $this->actingAs($this->patron)->get("/appareils/{$device->id}")->assertSee(fcfa(95000));
    }

    public function test_un_appareil_vendu_ne_change_plus_de_prix(): void
    {
        $device = Device::factory()->for($this->shopA)->sold()->create(['sale_price' => 130000]);

        $this->actingAs($this->patron)->patch("/appareils/{$device->id}/prix", ['sale_price' => 1000])->assertForbidden();
    }

    public function test_le_patron_corrige_l_imei(): void
    {
        $device = $this->purchased();

        $this->actingAs($this->patron)->get("/appareils/{$device->id}/corriger")->assertOk();
        $this->put("/appareils/{$device->id}/corriger", [
            'phone_model_id' => $device->phone_model_id, 'imei' => '352099000000006', 'condition' => 'occasion',
            'acquisition_cost' => 95000, 'storage' => '64 Go', 'color' => '',
        ])->assertRedirect("/appareils/{$device->id}");

        $this->assertSame('352099000000006', $device->fresh()->imei);
        $log = Activity::where('log_name', 'stock')->firstOrFail();
        $this->assertSame('490154203237518', $log->properties['old']['imei']);
        $this->assertSame('352099000000006', $log->properties['attributes']['imei']);
        $this->assertSame($this->shopA->id, $log->shop_id);
        $this->get("/appareils/{$device->id}")->assertSee('Fiche corrigée');
    }

    public function test_correction_refusee_pour_un_gerant(): void
    {
        $device = $this->purchased();

        $this->actingAs($this->gerant)->get("/appareils/{$device->id}/corriger")->assertForbidden();
        $this->actingAs($this->gerant)->put("/appareils/{$device->id}/corriger", ['imei' => '352099000000006'])->assertForbidden();
    }

    public function test_correction_imei_deja_utilise_refusee(): void
    {
        $device = $this->purchased();
        Device::factory()->for($this->shopB)->create(['imei' => '352099000000006']);

        $this->actingAs($this->patron)->put("/appareils/{$device->id}/corriger", [
            'phone_model_id' => $device->phone_model_id, 'imei' => '352099000000006', 'condition' => 'occasion',
            'acquisition_cost' => 95000,
        ])->assertSessionHasErrors('imei');
        $this->assertSame('490154203237518', $device->fresh()->imei);
    }

    public function test_le_gerant_ne_voit_pas_l_ancien_prix_d_achat_dans_l_historique_d_une_correction(): void
    {
        $device = $this->purchased('occasion', 95000);
        $this->actingAs($this->patron)->put("/appareils/{$device->id}/corriger", [
            'phone_model_id' => $device->phone_model_id, 'imei' => $device->imei, 'condition' => 'occasion',
            'acquisition_cost' => 97000,
        ]);

        $this->actingAs($this->gerant)->get("/appareils/{$device->id}")
            ->assertSee('Fiche corrigée')
            ->assertDontSee(fcfa(95000))
            ->assertDontSee(fcfa(97000));
    }
}
