<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\TradeIn;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

class ReportScreenTest extends TestCase
{
    use BuildsCredits, BuildsSuppliers, RefreshDatabase;

    private const KEYS = ['evolution', 'boutiques', 'caisse', 'benefice', 'stock', 'trocs-dettes', 'dettes-fournisseurs', 'achats-qualite'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:00:00');
        $this->setUpSales();
    }

    /** Une vente au comptant, un troc et un crédit dans la boutique A ; une vente dans B. */
    private function activity(): void
    {
        $sold = [$this->deviceIn($this->a), $this->deviceIn($this->b)];
        $trade = $this->creditDevice($this->a);
        $this->purchaseOf($this->supplier(['name' => 'Grossiste Adjamé']), 90000);
        $this->credit($this->a);
        $this->sell(['imeis' => [$sold[0]->imei], 'payments' => $this->cash(250000)]);
        $this->trade($trade);
        $this->sell(['imeis' => [$sold[1]->imei], 'payments' => $this->cash(250000)], $this->vendeurB);
    }

    public function test_chaque_ecran_s_ouvre_vide_puis_rempli_quelle_que_soit_la_boutique_consultee(): void
    {
        $this->actingAs($this->patron);
        foreach (self::KEYS as $key) {
            $this->get("/rapports/{$key}")->assertOk();
        }
        $this->activity();
        $this->actingAs($this->patron);
        // Le patron consulte B et demande les deux boutiques : les lignes de A s'affichent, sans lien vers une fiche invisible.
        foreach ([null, $this->b->id] as $viewed) {
            $this->post('/boutique-consultee', ['shop_id' => $viewed]);
            app()->forgetScopedInstances();
            foreach (self::KEYS as $key) {
                $this->get("/rapports/{$key}?boutiques[]={$this->a->id}&boutiques[]={$this->b->id}")->assertOk()->assertSee('Fichier Excel');
            }
        }
        $this->get("/rapports/trocs-dettes?boutiques[]={$this->a->id}")->assertSee(fcfa(100000))->assertDontSee(route('ventes.show', TradeIn::withoutGlobalScopes()->sole()->sale_id));
        $this->get('/rapports/inconnu')->assertNotFound();
    }

    public function test_evolution_dessine_les_courbes_et_dit_sans_comparaison(): void
    {
        $this->actingAs($this->patron)->get('/rapports/evolution')->assertOk()->assertSee('Pas encore de comparaison')->assertSee('Rien de particulier');
        $this->activity();
        $this->actingAs($this->patron);
        $page = $this->get('/rapports/evolution')->assertOk()->assertSeeInOrder(['À surveiller', "L'essentiel", 'Vend-on plus', 'Le stock suit-il', 'Les modèles qui rapportent'])
            ->assertSee(fcfa(800000))->getContent();
        $this->assertSame(8, substr_count($page, '<svg viewBox="0 0 360'));
        $this->assertStringNotContainsString('NAN', $page);
        $this->get('/rapports/evolution?periode=jours')->assertOk()->assertSee('30 derniers jours');
    }

    public function test_un_gerant_ne_lit_que_sa_boutique_et_sans_marge(): void
    {
        $this->activity();
        $this->actingAs($this->gerantA)->get('/rapports')->assertForbidden();
        $this->get('/menu')->assertDontSee('Rapports');
        $this->gerantA->givePermissionTo('rapports.voir');

        $this->get('/menu')->assertSee('Rapports');
        $this->get('/rapports')->assertOk()->assertSee('Caisse du jour')->assertDontSee('Bénéfice par téléphone')->assertDontSee('Évolution');
        foreach (['evolution', 'boutiques', 'benefice', 'dettes-fournisseurs', 'achats-qualite'] as $key) {
            $this->get("/rapports/{$key}")->assertForbidden();
        }
        $this->get("/rapports/caisse?boutiques[]={$this->b->id}")->assertOk()->assertDontSee($this->b->displayName())->assertDontSee('boutiques[]" value="'.$this->b->id, false);
        $this->get('/rapports/stock')->assertOk()->assertDontSee('Prix de revient')->assertDontSee('coût moyen');
    }

    public function test_accueil_du_patron_une_ligne_par_boutique(): void
    {
        $this->activity();
        $this->actingAs($this->patron);
        $this->get('/')->assertOk()->assertSee('À payer aux fournisseurs')->assertSee('Évolution')->assertSee('Consulter')
            ->assertSeeInOrder([$this->a->displayName(), '3 ventes', fcfa(550000), 'Tiroir '.fcfa(360000), $this->b->displayName(), '1 vente', fcfa(250000)]);

        $queries = 0;
        \DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->get('/');
        $two = $queries;
        Shop::factory()->count(5)->create();
        $queries = 0;
        app(ShopContext::class);
        $this->get('/')->assertOk();
        $this->assertSame($two, $queries);
    }
}
