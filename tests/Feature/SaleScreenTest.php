<?php

namespace Tests\Feature;

use App\Actions\Sales\ReviewDiscount;
use App\Enums\DeviceStatus;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Sale;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSales;
use Tests\TestCase;

class SaleScreenTest extends TestCase
{
    use BuildsSales {
        deviceIn as private baseDeviceIn;
    }
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    /** Le stock est créé par le patron : un vendeur connecté ne peut pas écrire dans une autre boutique. */
    protected function deviceIn(Shop $shop, array $attributes = []): Device
    {
        $this->actAs($this->patron);

        return $this->baseDeviceIn($shop, $attributes);
    }

    private function payload(array $overrides = []): array
    {
        $phone = $this->deviceIn($this->a);
        $this->actAs($this->vendeurA);

        return $overrides + [
            'idempotency_key' => (string) Str::uuid(),
            'customer_id' => $this->customer->id,
            'warranty_days' => 0,
            'discount' => 0,
            'imeis' => [$phone->imei],
            'accessories' => [],
            'payments' => [['method' => 'especes', 'amount' => 250000]],
        ];
    }

    private function pendingSale(): Sale
    {
        return $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'discount' => 20000]);
    }

    public function test_vente_complete_depuis_l_ecran(): void
    {
        $payload = $this->payload();
        $response = $this->post('/ventes', $payload);

        $sale = Sale::firstOrFail();
        $response->assertRedirect(route('ventes.show', $sale));
        $this->get(route('ventes.show', $sale))->assertSee('Vente enregistrée')->assertSee($sale->number)
            ->assertSee(route('ventes.ticket', $sale), false)->assertSee(route('ventes.pdf', $sale), false);
    }

    public function test_vente_hors_plafond_depuis_l_ecran(): void
    {
        $payload = $this->payload(['discount' => 20000, 'payments' => []]);
        $this->post('/ventes', $payload)->assertRedirect();
        $sale = Sale::firstOrFail();
        $this->get(route('ventes.show', $sale))->assertSee('Vente envoyée pour validation');

        $this->actAs($this->gerantA);
        $this->assertTask($this->get('/'), 1, 'Vente à valider');
        $this->actAs($this->gerantB);
        $this->get('/')->assertDontSeeText('Vente à valider');

        app(ReviewDiscount::class)->handle($this->gerantA, $sale, true, null);
        $this->actAs($this->vendeurA);
        $this->assertTask($this->get('/'), 1, 'Vente à encaisser');
    }

    public function test_accueil_ventes_du_jour(): void
    {
        $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $this->sell(['imeis' => [$this->deviceIn($this->b)->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]], $this->vendeurB);

        $this->actAs($this->vendeurA);
        $this->get('/')->assertSeeTextInOrder(['Ventes du jour', fcfa(250000), '1 vente']);
    }

    public function test_boutons_selon_le_statut_et_les_droits(): void
    {
        $pending = $this->pendingSale();
        $this->actAs($this->gerantA);
        $this->get(route('ventes.show', $pending))->assertSee('Accepter la remise')->assertSee('Refuser la remise');

        app(ReviewDiscount::class)->handle($this->gerantA, $pending, false, 'trop');
        $this->actAs($this->vendeurA);
        $this->get(route('ventes.show', $pending))->assertSee('Changer la remise')->assertSee('Abandonner')->assertDontSee('Accepter la remise');

        $toCollect = $this->pendingSale();
        app(ReviewDiscount::class)->handle($this->gerantA, $toCollect, true, null);
        $this->actAs($this->vendeurA);
        $this->get(route('ventes.show', $toCollect))->assertSee('Encaisser');

        $paid = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $this->get(route('ventes.show', $paid))->assertDontSee('Annuler la vente');
        $this->actAs($this->patron);
        $this->get(route('ventes.show', $paid))->assertSee('Annuler la vente');
    }

    public function test_montants_invalides_refuses(): void
    {
        $cable = $this->productIn($this->a);
        $this->actAs($this->vendeurA);

        foreach (['-1', '1.5', ''] as $discount) {
            $this->from('/ventes/nouvelle')->post('/ventes', $this->payload(['discount' => $discount]))
                ->assertSessionHasErrors('discount');
        }

        $this->post('/ventes', $this->payload(['payments' => [['method' => 'especes', 'amount' => 0]]]))
            ->assertSessionHasErrors('payments.0.amount');

        $this->post('/ventes', $this->payload(['imeis' => [], 'accessories' => [['product_id' => $cable->id, 'quantity' => 0]]]))
            ->assertSessionHasErrors('accessories.0.quantity');

        $this->assertSame(0, Sale::count());
    }

    public function test_le_patron_en_vue_toutes_choisit_la_boutique(): void
    {
        $this->actingAs($this->patron)->get('/ventes/nouvelle')
            ->assertOk()->assertSee('Choisissez la boutique')->assertDontSee('Encaisser')->assertDontSee('name="idempotency_key"', false);

        $this->withSession(['selected_shop_id' => $this->a->id])->get('/ventes/nouvelle')
            ->assertOk()->assertSee('Encaisser');
    }

    public function test_bandeau_inventaire_en_cours(): void
    {
        $this->actingAs($this->vendeurA)->get('/ventes/nouvelle')
            ->assertDontSee('Un inventaire est en cours');

        Inventory::factory()->create(['shop_id' => $this->a->id, 'opened_by' => $this->gerantA->id]);

        $this->get('/ventes/nouvelle')
            ->assertSee('Un inventaire est en cours : la vente sera prise en compte à la validation.');
    }

    public function test_recherche_d_articles(): void
    {
        $phone = $this->deviceIn($this->a);
        $reserved = $this->deviceIn($this->a, ['status' => DeviceStatus::Reserve]);
        $other = $this->deviceIn($this->b);
        $coque = $this->productIn($this->a, Accessory::factory()->create(['name' => 'Coque transparente']));
        $this->productIn($this->b, Accessory::factory()->create(['name' => 'Coque autre boutique']));

        $this->actingAs($this->vendeurA);

        $byImei = $this->getJson('/ventes/articles?q='.$phone->imei)->assertOk();
        $byImei->assertJsonCount(1)->assertJsonPath('0.type', 'device')->assertJsonPath('0.id', $phone->id)
            ->assertJsonPath('0.imei', $phone->imei)->assertJsonPath('0.sale_price', 250000);

        $this->getJson('/ventes/articles?q='.$reserved->imei)->assertOk()->assertJsonCount(0);
        $this->getJson('/ventes/articles?q='.$other->imei)->assertOk()->assertJsonCount(0);

        $byName = $this->getJson('/ventes/articles?q=coque')->assertOk();
        $byName->assertJsonCount(1)->assertJsonPath('0.type', 'product')->assertJsonPath('0.id', $coque->id)
            ->assertJsonPath('0.quantity', 10)->assertJsonPath('0.sale_price', 3000);
    }

    public function test_aucun_cout_sans_marges(): void
    {
        $phone = $this->deviceIn($this->a);
        $this->productIn($this->a, Accessory::factory()->create(['name' => 'Coque test']));
        $sale = $this->sell(['imeis' => [$phone->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);

        $this->actAs($this->vendeurA);
        foreach (array_merge($this->getJson('/ventes/articles?q='.$phone->imei)->json(), $this->getJson('/ventes/articles?q=coque')->json()) as $row) {
            foreach (['acquisition_cost', 'repair_cost', 'average_cost', 'unit_cost', 'cost'] as $key) {
                $this->assertArrayNotHasKey($key, $row);
            }
        }
        $this->get(route('ventes.show', $sale))->assertOk()->assertDontSee(fcfa(200000), false)->assertDontSee('Bénéfice');

        $this->actAs($this->patron);
        $this->get(route('ventes.show', $sale))->assertSee(fcfa(200000), false)->assertSee(fcfa(50000), false)->assertSee('Bénéfice');
    }

    public function test_onglets_de_la_liste(): void
    {
        $paid = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $pending = $this->pendingSale();
        $otherShop = $this->sell(['imeis' => [$this->deviceIn($this->b)->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]], $this->vendeurB);

        $this->actAs($this->vendeurA);
        $this->get('/ventes?onglet=jour')->assertSee($paid->number)->assertDontSee($pending->displayNumber())->assertDontSee($otherShop->number);
        $this->get('/ventes?onglet=attente')->assertSee($pending->displayNumber())->assertDontSee($paid->number);
        $this->get('/ventes?onglet=toutes&statut=payee')->assertSee($paid->number)->assertDontSee($pending->displayNumber());

        $this->actAs($this->vendeurB);
        $this->get('/ventes?onglet=toutes')->assertSee($otherShop->number)->assertDontSee($paid->number);
        $this->get(route('ventes.show', $paid))->assertNotFound();

        Sale::factory()->count(26)->paid()->create(['shop_id' => $this->b->id]);
        $this->actAs($this->vendeurB);
        $this->get('/ventes?onglet=toutes')->assertSee('page=2');
    }

    public function test_fiche_client_montre_les_achats_de_sa_boutique_seulement(): void
    {
        $mine = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $theirs = $this->sell(['imeis' => [$this->deviceIn($this->b)->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]], $this->vendeurB);

        $this->actAs($this->vendeurA);
        $this->get(route('clients.show', $this->customer))->assertSee($mine->number)->assertDontSee($theirs->number);

        $this->actAs($this->patron);
        $this->get(route('clients.show', $this->customer))->assertSee($mine->number)->assertSee($theirs->number);
    }

    public function test_actions_du_workflow_depuis_les_ecrans(): void
    {
        $sale = $this->pendingSale();

        $this->actAs($this->gerantA);
        $this->post(route('ventes.review', $sale), ['decision' => 'accepter'])->assertRedirect(route('ventes.show', $sale));
        $this->assertSame('a_encaisser', $sale->fresh()->status->value);

        $this->actAs($this->vendeurB);
        $this->post(route('ventes.collect', $sale), ['payments' => []])->assertNotFound();

        $this->actAs($this->vendeurA);
        $this->post(route('ventes.collect', $sale), ['payments' => [['method' => 'especes', 'amount' => 230000]]])->assertRedirect()->assertSessionMissing('sale_saved_shop');
        $this->assertSame('payee', $sale->fresh()->status->value);

        $this->actAs($this->vendeurA);
        $this->patch(route('ventes.cancel', $sale), ['reason' => 'x'])->assertForbidden();
        $this->actAs($this->patron);
        $this->patch(route('ventes.cancel', $sale), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->patch(route('ventes.cancel', $sale), ['reason' => 'Client revenu'])->assertRedirect();
        $this->assertSame('annulee', $sale->fresh()->status->value);

        $other = $this->pendingSale();
        $this->actAs($this->vendeurA);
        $this->patch(route('ventes.discount', $other), ['discount' => 10000])->assertRedirect();
        $this->assertSame('a_encaisser', $other->fresh()->status->value);
        $this->patch(route('ventes.abandon', $other))->assertRedirect();
        $this->assertSame('abandonnee', $other->fresh()->status->value);
    }
}
