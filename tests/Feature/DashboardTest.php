<?php

namespace Tests\Feature;

use App\Actions\Suppliers\CorrectSupplierAccount;
use App\Enums\DeviceStatus;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ShopContext;
use App\Support\SupplierAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsSupplierReturns;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use BuildsSupplierReturns, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierReturns();
        $this->a->update(['name' => 'Nonké', 'city' => 'Abengourou']);
        $this->b->update(['name' => 'Nonké', 'city' => 'Bondoukou']);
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

    /** Facture achetée le 1er décembre, à payer pour cette date. */
    private function invoiceDue(string $dueOn, int $cost, ?Shop $shop = null, ?Supplier $supplier = null): Purchase
    {
        return $this->purchaseOf($supplier ?? $this->grossiste, $cost, [
            'shop_id' => ($shop ?? $this->a)->id, 'purchased_on' => '2026-12-01', 'due_on' => $dueOn,
        ]);
    }

    private function dashboardAs(User $user, ?Shop $shop = null): TestResponse
    {
        $this->actAs($user);
        if ($user->isPatron()) {
            app(ShopContext::class)->select($shop?->id);
        }

        return $this->get('/')->assertOk();
    }

    public function test_accueil_factures_a_payer_et_en_retard(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $autre = $this->supplier(['name' => 'Autre grossiste']);
        $this->invoiceDue('2026-12-22', 40000);
        $this->invoiceDue('2026-12-10', 3000);
        $this->invoiceDue('2026-12-23', 10000);
        $this->payOutside($this->invoiceDue('2026-12-30', 25000, supplier: $autre), 5000);
        $this->invoiceDue('2026-12-31', 700000);
        $this->payOutside($this->invoiceDue('2026-12-15', 60000), 60000);
        $this->invoiceDue('2026-12-20', 900000, $this->b, $autre);
        $this->invoiceDue('2026-12-28', 80000, $this->b, $autre);

        $gerant = $this->gerantA;
        $gerant->givePermissionTo('fournisseurs.payer');
        $this->dashboardAs($gerant)
            ->assertSeeInOrder(['1', 'Fournisseur en retard', fcfa(43000), '2', 'Fournisseurs à payer dans les 7 jours', fcfa(30000)])
            ->assertSee('href="'.route('arrivages.index', ['etat' => 'en_retard']).'"', false)
            ->assertDontSee(fcfa(943000));
        $this->dashboardAs($this->patron, $this->b)->assertSeeInOrder(['1', 'Fournisseur en retard', fcfa(900000), '1', 'Fournisseur à payer dans les 7 jours', fcfa(80000)]);
        $this->dashboardAs($this->patron)->assertSeeInOrder(['2', 'Fournisseurs en retard', fcfa(943000), 'à payer dans les 7 jours', fcfa(110000)]);

        // Sans droit aux montants : ni chiffre, ni carte.
        $this->assertFalse($this->gerantB->canAny(['marges.voir', 'fournisseurs.payer']));
        $this->dashboardAs($this->gerantB)->assertDontSee('dans les 7 jours')->assertDontSee('Fournisseur en retard')->assertDontSee('Fournisseurs en retard')->assertDontSee(fcfa(900000));
    }

    /** L'avoir d'une boutique ne réduit jamais la dette d'une autre, dans la vue « toutes ». */
    public function test_accueil_avoir_d_une_autre_boutique_ne_compense_pas(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $this->invoiceDue('2026-12-22', 40000);
        $paid = $this->invoiceDue('2026-12-22', 30000, $this->b);
        $this->payOutside($paid, 30000);
        app(CorrectSupplierAccount::class)->handle($this->patron, $paid, -30000, 'Remise accordée', (string) Str::uuid());
        $this->assertSame(30000, SupplierAccount::credit($this->b->id, $this->grossiste->id));

        $this->dashboardAs($this->patron)->assertSeeInOrder(['1', 'Fournisseur en retard', fcfa(40000)])->assertDontSee('dans les 7 jours');
        $this->dashboardAs($this->patron, $this->b)->assertDontSee('Fournisseur en retard')->assertDontSee('Fournisseurs en retard');
    }

    public function test_accueil_retours_en_alerte(): void
    {
        $this->travelTo('2026-12-01 10:00:00');
        $this->sendBack([$this->boughtDevice()->imei]);
        $this->sendBack([$this->boughtDevice()->imei]);
        $this->sendBack([$this->boughtDevice(purchase: ['shop_id' => $this->b->id])->imei], actor: $this->gerantB);
        $this->travelTo('2026-12-23 10:00:00');
        $this->sendBack([$this->boughtDevice()->imei]);

        $link = 'href="'.route('retours-fournisseur.index').'"';
        $this->dashboardAs($this->gerantA)->assertSee($link, false)->assertSeeInOrder(['2', 'Retours fournisseur en alerte'])
            ->assertViewHas('suppliers', fn (array $s) => $s['returnsAlert'] === 2);
        $this->dashboardAs($this->patron)->assertViewHas('suppliers', fn (array $s) => $s['returnsAlert'] === 3);
        $this->dashboardAs($this->patron, $this->b)->assertViewHas('suppliers', fn (array $s) => $s['returnsAlert'] === 1);
        $this->dashboardAs($this->vendeurA)->assertDontSee('Retours fournisseur en alerte');
    }

    public function test_accueil_nombre_de_requetes_constant(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->dashboardAs($this->patron);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->invoiceDue('2026-12-22', 1000);
        $this->invoiceDue('2026-12-24', 1000);
        $count(); // première page : caches des droits et des réglages
        $few = $count();
        foreach (range(1, 6) as $i) {
            $this->invoiceDue('2026-12-22', 1000, supplier: $this->supplier());
            $this->invoiceDue('2026-12-24', 1000, $this->b, $this->supplier());
        }
        $this->assertSame($few, $count());
    }

    public function test_a_faire_du_plus_urgent_au_moins_urgent_et_accorde(): void
    {
        $this->dashboardAs($this->gerantA)->assertSee('Rien en attente pour le moment.');

        Device::factory()->for($this->a)->count(2)->create(['status' => DeviceStatus::AReparer]);
        $this->invoiceDue(now()->subDay()->toDateString(), 40000);

        $home = $this->dashboardAs($this->patron, $this->a)->assertSeeInOrder(['Fournisseur en retard', 'Appareils à réparer'])->assertDontSee('Rien en attente');
        $this->assertTask($home, 1, 'Fournisseur en retard');
        $this->assertTask($home, 2, 'Appareils à réparer');
    }

    /** Un patron qui voit toutes les boutiques en choisit une sur place, puis revient au même écran. */
    public function test_ecrans_d_une_seule_boutique_proposent_de_la_choisir(): void
    {
        $this->actingAs($this->patron);
        foreach (['ventes.create', 'trocs.create', 'credits.create', 'caisse.index'] as $route) {
            $this->get(route($route))->assertOk()->assertSee('Choisissez ')
                ->assertSee('name="shop_id" value="'.$this->a->id.'"', false)->assertSee('name="shop_id" value="'.$this->b->id.'"', false);
        }

        $this->from(route('ventes.create'))->post(route('shop-context.update'), ['shop_id' => $this->a->id])->assertRedirect(route('ventes.create'));
        $this->get(route('ventes.create'))->assertOk()->assertDontSee('Choisissez la boutique')->assertSee('Panier');
    }
}
