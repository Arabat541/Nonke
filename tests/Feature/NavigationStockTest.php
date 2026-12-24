<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NavigationStockTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->shop = Shop::factory()->create();
    }

    public function test_le_menu_du_vendeur_contient_stock(): void
    {
        $labels = array_column(Navigation::for(User::factory()->vendeur($this->shop)->create()), 'label');

        $this->assertSame(['Accueil', 'Vendre', 'Ventes', 'Stock', 'Clients', 'Crédits', 'Caisse', 'SAV'], $labels);
    }

    public function test_le_menu_du_patron_contient_stock_et_catalogue(): void
    {
        $labels = array_column(Navigation::for(User::factory()->patron()->create()), 'label');

        $this->assertSame(['Accueil', 'Vendre', 'Ventes', 'Stock', 'Clients', 'Crédits', 'Caisse', 'SAV', 'Transferts', 'Inventaires', 'Fournisseurs', 'Rapports', 'Catalogue', 'Boutiques', 'Comptes', 'Journal', 'Réglages'], $labels);
    }

    public function test_la_barre_du_bas_a_au_plus_cinq_entrees(): void
    {
        $patron = User::factory()->patron()->create();

        $html = $this->actingAs($patron)->get('/')->assertOk()->getContent();
        preg_match('/<nav class="fixed inset-x-0 bottom-0.*?<\/nav>/s', $html, $bottom);
        $this->assertSame(5, substr_count($bottom[0], '<li>'));
        $this->assertStringContainsString(route('menu'), $bottom[0]);

        $this->get('/menu')->assertOk()->assertSee('Journal')->assertSee('Réglages');
    }

    public function test_l_accueil_du_patron_montre_les_neufs_sans_prix(): void
    {
        Device::factory()->for($this->shop)->brandNew()->create(['sale_price' => null]);

        $this->assertTask($this->actingAs(User::factory()->patron()->create())->get('/'), 1, 'Appareil neuf sans prix');
    }

    public function test_l_accueil_de_la_boutique_montre_le_stock_et_les_alertes(): void
    {
        Device::factory()->for($this->shop)->count(2)->create();
        Product::factory()->for($this->shop)->create(['quantity' => 1, 'alert_threshold' => 2]);
        $gerant = User::factory()->gerant($this->shop)->create();

        $home = $this->actingAs($gerant)->get('/')
            ->assertSeeTextInOrder(['Appareils en stock', '2'])
            ->assertDontSee('Nouvelle facture');
        $this->assertTask($home, 1, 'Accessoire sous le seuil');

        $gerant->givePermissionTo('stock.acheter');
        $this->actingAs($gerant->fresh())->get('/')->assertSee('Nouvelle facture');
    }

    public function test_le_seeder_de_demo_remplit_le_stock(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $shops = Shop::whereIn('receipt_prefix', ['ABG', 'AGN'])->get();
        $this->assertCount(2, $shops);
        foreach ($shops as $shop) {
            $this->assertGreaterThan(0, Device::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
            $this->assertGreaterThan(0, Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        }
    }
}
