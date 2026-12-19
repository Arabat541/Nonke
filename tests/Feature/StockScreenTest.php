<?php

namespace Tests\Feature;

use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockScreenTest extends TestCase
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

    public function test_le_vendeur_voit_le_stock_de_sa_boutique_seulement(): void
    {
        Device::factory()->for($this->shopA)->create(['imei' => '111111111111111']);
        Device::factory()->for($this->shopB)->create(['imei' => '222222222222222']);

        $this->actingAs($this->vendeur)->get('/stock')
            ->assertOk()
            ->assertSee('111111111111111')
            ->assertDontSee('222222222222222');
    }

    public function test_recherche_par_imei_partiel(): void
    {
        Device::factory()->for($this->shopA)->create(['imei' => '351234567890123']);
        Device::factory()->for($this->shopA)->create(['imei' => '359999999999999']);

        $this->actingAs($this->vendeur)->get('/stock?imei=4567 890')
            ->assertSee('351234567890123')
            ->assertDontSee('359999999999999');
    }

    public function test_filtre_statut_et_etat(): void
    {
        Device::factory()->for($this->shopA)->create(['imei' => '111111111111111', 'condition' => DeviceCondition::Neuf]);
        Device::factory()->for($this->shopA)->create(['imei' => '222222222222222', 'condition' => DeviceCondition::Occasion]);
        Device::factory()->for($this->shopA)->sold()->create(['imei' => '333333333333333', 'condition' => DeviceCondition::Neuf]);

        $this->actingAs($this->vendeur)->get('/stock?etat=neuf&statut=en_stock')
            ->assertSee('111111111111111')
            ->assertDontSee('222222222222222')
            ->assertDontSee('333333333333333');
    }

    public function test_les_vendus_sont_masques_par_defaut(): void
    {
        Device::factory()->for($this->shopA)->sold()->create(['imei' => '333333333333333']);

        $this->actingAs($this->vendeur)->get('/stock')->assertDontSee('333333333333333');
        $this->get('/stock?statut=vendu')->assertSee('333333333333333');
    }

    public function test_filtre_par_modele(): void
    {
        $a15 = PhoneModel::factory()->create(['name' => 'Galaxy A15']);
        Device::factory()->for($this->shopA)->create(['imei' => '111111111111111', 'phone_model_id' => $a15->id]);
        Device::factory()->for($this->shopA)->create(['imei' => '222222222222222']);

        $this->actingAs($this->vendeur)->get("/stock?modele={$a15->id}")
            ->assertSee('111111111111111')
            ->assertDontSee('222222222222222');
    }

    public function test_le_patron_voit_les_neufs_sans_prix(): void
    {
        Device::factory()->for($this->shopA)->brandNew()->create(['imei' => '111111111111111', 'sale_price' => null]);
        Device::factory()->for($this->shopB)->brandNew()->create(['imei' => '222222222222222', 'sale_price' => null]);
        Device::factory()->for($this->shopA)->brandNew()->create(['imei' => '333333333333333', 'sale_price' => 150000]);

        $this->actingAs($this->patron)->get('/stock')
            ->assertSeeText('2 appareils neufs sans prix');

        $this->get('/stock?etat=neuf&sans_prix=1')
            ->assertSee('111111111111111')
            ->assertSee('222222222222222')
            ->assertDontSee('333333333333333');
    }

    public function test_le_gerant_ne_voit_pas_le_bloc_neufs_sans_prix(): void
    {
        Device::factory()->for($this->shopA)->brandNew()->create(['sale_price' => null]);

        $this->actingAs($this->gerant)->get('/stock')->assertDontSee('neuf sans prix');
    }

    public function test_le_gerant_ne_voit_pas_les_couts(): void
    {
        Device::factory()->for($this->shopA)->create(['acquisition_cost' => 95000, 'sale_price' => 130000]);
        Product::factory()->for($this->shopA)->create(['average_cost' => 1650, 'sale_price' => 3000]);

        $this->actingAs($this->gerant)->get('/stock')->assertSee(fcfa(130000))->assertDontSee(fcfa(95000));
        $this->get('/stock/accessoires')->assertSee(fcfa(3000))->assertDontSee(fcfa(1650));
    }

    public function test_le_patron_voit_les_couts(): void
    {
        Device::factory()->for($this->shopA)->create(['acquisition_cost' => 95000]);
        Product::factory()->for($this->shopA)->create(['average_cost' => 1650]);

        $this->actingAs($this->patron)->get('/stock')->assertSee(fcfa(95000));
        $this->get('/stock/accessoires')->assertSee(fcfa(1650));
    }

    public function test_le_patron_en_vue_toutes_voit_la_boutique_de_chaque_appareil(): void
    {
        Device::factory()->for($this->shopA)->create();

        $this->actingAs($this->patron)->get('/stock')->assertSee($this->shopA->displayName());
    }

    public function test_filtre_sous_le_seuil(): void
    {
        Product::factory()->for($this->shopA)->for(Accessory::factory()->state(['name' => 'Coque bas']))->create(['quantity' => 2, 'alert_threshold' => 3]);
        Product::factory()->for($this->shopA)->for(Accessory::factory()->state(['name' => 'Coque haut']))->create(['quantity' => 20, 'alert_threshold' => 3]);

        $this->actingAs($this->vendeur)->get('/stock/accessoires')
            ->assertSee('Coque bas')->assertSee('Coque haut')->assertSee('Sous le seuil');

        $this->get('/stock/accessoires?sous_seuil=1')
            ->assertSee('Coque bas')->assertDontSee('Coque haut');
    }

    public function test_recherche_d_accessoire_par_nom(): void
    {
        Product::factory()->for($this->shopA)->for(Accessory::factory()->state(['name' => 'Chargeur 25 W']))->create();
        Product::factory()->for($this->shopA)->for(Accessory::factory()->state(['name' => 'Écouteurs']))->create();

        $this->actingAs($this->vendeur)->get('/stock/accessoires?q=charg')
            ->assertSee('Chargeur 25 W')->assertDontSee('Écouteurs');
    }

    public function test_le_statut_affiche_en_francais(): void
    {
        Device::factory()->for($this->shopA)->create(['status' => DeviceStatus::AReparer]);

        $this->actingAs($this->vendeur)->get('/stock')->assertSee('À réparer');
    }
}
