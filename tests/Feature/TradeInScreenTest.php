<?php

namespace Tests\Feature;

use App\Actions\Sales\ReviewDiscount;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Http\Controllers\ReceiptController;
use App\Models\AfterSale;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTradeIns;
use Tests\TestCase;

/** Écrans du troc : assistant, fiche, reçus, liste, accueil, SAV. */
class TradeInScreenTest extends TestCase
{
    use BuildsTradeIns, RefreshDatabase;

    private const OLD = '356938035643809';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    private function phone(): Device
    {
        return $this->deviceIn($this->a, ['sale_price' => 150000, 'acquisition_cost' => 113131]);
    }

    /** @return array<string, mixed> */
    private function form(Device $device, array $trade = [], array $overrides = []): array
    {
        return array_diff_key($this->tradeData($device, $trade, $overrides), ['shop_id' => true]);
    }

    public function test_parcours_complet(): void
    {
        $this->deductions(['fissures' => ['grave' => 15000]]);
        $phone = $this->phone();
        $this->actAs($this->vendeurA);
        $this->get(route('ventes.create'))->assertOk()->assertSee(route('trocs.create'));
        $this->get(route('trocs.create'))->assertOk()->assertSee('Santé de la batterie')->assertSee('tradeInForm', false)
            ->assertViewHas('config', fn (array $c) => $c['amounts']['fissures']['grave'] === 15000 && $c['canExceed'] && ! $c['canValidate']);

        $form = $this->form($phone, ['answers' => $this->answers(['fissures' => 'grave']), 'suggested_price' => 85000, 'final_price' => 95000], ['payments' => []]);
        $this->post(route('trocs.store'), $form)->assertSessionHasNoErrors()->assertSessionHas('trade_saved_shop', $this->a->id);
        $sale = Sale::sole();
        $show = route('ventes.show', $sale);
        $this->get($show)->assertOk()->assertSee("nonke.troc.{$this->a->id}", false)->assertSee('Encore chez le client')
            ->assertSee('Fissures · défaut grave')->assertSee(fcfa(85000))->assertDontSee('Accepter le prix')->assertDontSee('Changer la remise');

        $this->actAs($this->gerantA);
        $this->assertTask($this->get(route('dashboard')), 1, 'Vente à valider');
        $this->get($show)->assertSee('Prix de reprise à valider')->assertSee(fcfa(89250));
        $this->post(route('ventes.review', $sale), ['decision' => 'refuser', 'note' => 'Trop'])->assertSessionHas('status', 'Prix de reprise refusé.');
        $this->get(route('ventes.index', ['onglet' => 'attente']))->assertSee('Reprise refusée');

        $this->actAs($this->vendeurA);
        $this->patch(route('ventes.trade-price', $sale), ['final_price' => 160000])->assertSessionHasErrors('final_price');
        $this->patch(route('ventes.trade-price', $sale), ['final_price' => 89250])->assertSessionHasNoErrors();
        $this->get($show)->assertSee('Encaisser '.fcfa(60750))->assertSee('Prix de reprise modifié')->assertSee(fcfa(95000).' → '.fcfa(89250));
        $this->post(route('ventes.collect', $sale), ['payments' => $this->cash(60750)])->assertSessionHasNoErrors();
        $this->assertSame(SaleStatus::Payee, $sale->fresh()->status);
        $this->get($show)->assertSee('En boutique · À réparer')->assertSee(route('appareils.show', $this->deviceByImei(self::OLD)))->assertDontSee(fcfa(113131));

        $this->get(route('appareils.show', $this->deviceByImei(self::OLD)))->assertOk()->assertSee('ABG-V00001')->assertDontSee(fcfa(89250));
        $this->actAs($this->patron);
        $this->get(route('appareils.show', $this->deviceByImei(self::OLD)))->assertSee('prix de reprise '.fcfa(89250));
        $this->assertTask($this->get(route('dashboard')), 1, 'Appareil à réparer');
        $this->get(route('journal.index'))->assertOk()->assertSee('Prix de reprise refusé');
    }

    public function test_erreurs_renvoyees(): void
    {
        $phone = $this->phone();
        $this->actAs($this->vendeurA);
        $this->post(route('trocs.store'), $this->form($phone, ['answers' => $this->answers(['sans_credit' => 'non'])]))->assertSessionHasErrors('trade.answers.sans_credit');
        $this->post(route('trocs.store'), $this->form($phone, ['declared' => null]))->assertSessionHasErrors('trade.declared');
        $this->post(route('trocs.store'), $this->form($phone, ['answers' => null]))->assertSessionHasErrors('trade.answers.fissures');
        $this->post(route('trocs.store'), ['trade' => ['starting_value' => 'x']] + $this->form($phone))
            ->assertSessionHasErrors(['trade.starting_value', 'trade.phone_model_id', 'trade.imei', 'trade.final_price']);
        $this->post(route('trocs.store'), [])->assertSessionHasErrors(['idempotency_key', 'imei', 'trade']);
        // L'écran reçoit les erreurs, pour rouvrir la bonne étape.
        $this->from(route('trocs.create'))->followingRedirects()->post(route('trocs.store'), $this->form($phone, ['declared' => null]))
            ->assertOk()->assertSee('"trade.declared":["Le client doit', false);
        $this->assertSame(0, Sale::count());
    }

    public function test_acces(): void
    {
        $phone = $this->phone();
        $sale = $this->trade($phone, ['final_price' => 110000], ['payments' => []]);

        $this->actAs($this->vendeurB);
        $this->get(route('ventes.show', $sale))->assertNotFound();
        $this->patch(route('ventes.trade-price', $sale), ['final_price' => 1])->assertNotFound();
        $this->vendeurB->revokePermissionTo('ventes.vendre');
        $this->actAs($this->vendeurB->fresh());
        $this->get(route('trocs.create'))->assertForbidden();
        $this->post(route('trocs.store'), $this->form($phone))->assertForbidden();

        $this->actAs($this->patron);
        $this->get(route('trocs.create'))->assertOk()->assertSee('Choisissez la boutique');
        $this->post(route('trocs.store'), $this->form($phone))->assertSessionHasErrors('shop');
    }

    public function test_recus(): void
    {
        $phone = $this->phone();
        $sale = $this->trade($phone);
        $expected = [$phone->imei, self::OLD, fcfa(150000), '− '.fcfa(100000), 'Complément payé', fcfa(50000), $this->customer->name, 'pas volé', '90 jours'];

        $this->actAs($this->patron);
        $ticket = $this->get(route('ventes.ticket', $sale))->assertOk()->assertDontSee(fcfa(113131))->assertDontSee('Sous-total');
        $a5 = view('receipts.a5', app(ReceiptController::class)->data($sale->fresh()))->render();
        foreach ($expected as $text) {
            $ticket->assertSee($text);
            $this->assertStringContainsString(e($text), $a5);
        }
        $this->get(route('ventes.pdf', $sale))->assertOk()->assertHeader('content-type', 'application/pdf');

        // Une vente normale garde son reçu.
        $normal = $this->sell(['imeis' => [$this->phone()->imei], 'payments' => $this->cash(150000)]);
        $this->get(route('ventes.ticket', $normal))->assertSee('Sous-total')->assertDontSee('pas volé')->assertDontSee('Troc');
    }

    public function test_liste_et_filtre(): void
    {
        $trade = $this->trade($this->phone());
        $sale = $this->sell(['imeis' => [$this->phone()->imei], 'payments' => $this->cash(150000)]);

        $this->get(route('ventes.index', ['onglet' => 'toutes', 'type' => 'troc']))->assertOk()->assertSee($trade->number)->assertDontSee($sale->number);
        $this->get(route('ventes.index', ['onglet' => 'toutes', 'type' => 'vente']))->assertOk()->assertSee($sale->number)->assertDontSee($trade->number);
        $this->get(route('clients.show', $this->customer))->assertOk()->assertSee('Troc');
    }

    public function test_vendeur_cree_un_modele(): void
    {
        $this->actAs($this->vendeurA);
        PhoneModel::factory()->create(['brand' => 'Tecno', 'name' => 'Spark 10']);
        $data = ['brand' => 'Tecno', 'name' => 'Spark 10 ', 'category' => 'telephone'];
        $this->postJson(route('modeles.store'), $data)->assertStatus(422);
        $this->postJson(route('modeles.store'), ['name' => 'Camon 30'] + $data)->assertCreated();

        $this->vendeurA->revokePermissionTo('ventes.vendre');
        $this->actAs($this->vendeurA->fresh());
        $this->postJson(route('modeles.store'), ['name' => 'Pova'] + $data)->assertForbidden();
    }

    public function test_annulation_a_l_ecran(): void
    {
        $sale = $this->trade($this->phone(), [], ['warranty_days' => 0]);
        $this->gerantA->givePermissionTo('ventes.annuler');
        $this->actAs($this->gerantA);
        $this->get(route('ventes.show', $sale))->assertSee('À rendre au client')->assertDontSee('Donner un autre téléphone');

        $this->deviceByImei(self::OLD)->update(['status' => DeviceStatus::Vendu]);
        $this->get(route('ventes.show', $sale))->assertSee('Annulation impossible')->assertSee('Donner un autre téléphone (SAV)');
        $this->patch(route('ventes.cancel', $sale), ['reason' => 'x'])->assertSessionHasErrors('sale');
        $this->actAs($this->vendeurA);
        $this->get(route('ventes.show', $sale))->assertDontSee('Donner un autre téléphone (SAV)');

        $this->deviceByImei(self::OLD)->update(['status' => DeviceStatus::AReparer]);
        $this->actAs($this->gerantA);
        $this->patch(route('ventes.cancel', $sale), ['reason' => 'Regret'])->assertSessionHasNoErrors();
        $this->get(route('ventes.show', $sale))->assertOk()->assertSee('Rendu au client le');
        $this->get(route('ventes.ticket', $sale))->assertSee('ANNULÉE');
        $this->get(route('appareils.show', $this->deviceByImei(self::OLD)))->assertOk()->assertSee('Ancien téléphone rendu au client');
        $this->get(route('stock.devices'))->assertOk()->assertDontSee(self::OLD);
    }

    public function test_sav_d_un_troc_a_l_ecran(): void
    {
        $phone = $this->phone();
        $this->trade($phone);
        $this->post(route('sav.store'), ['imei' => $phone->imei, 'reason' => 'Panne', 'idempotency_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $sav = AfterSale::sole();
        $url = route('sav.show', $sav);

        $this->actAs($this->gerantA);
        $this->get($url)->assertOk()->assertSee("Rendre l'ancien téléphone et ".fcfa(50000))->assertSee('rien à payer')->assertDontSee('remboursez-le');
        $this->deviceByImei(self::OLD)->update(['status' => DeviceStatus::Perdu]);
        $this->get($url)->assertSee("aucun argent n'est rendu", false)->assertDontSee("Rendre l'ancien téléphone et");
        $data = ['place' => CashPlace::Tiroir->value, 'bucket' => CashBucket::Especes->value];
        $this->post(route('sav.refund', $sav), $data)->assertSessionHasErrors('after_sale');

        $this->deviceByImei(self::OLD)->update(['status' => DeviceStatus::AReparer]);
        $this->post(route('sav.refund', $sav), $data)->assertSessionHasNoErrors();
        $this->get($url)->assertSee('Ancien téléphone rendu');
        $this->get(route('sav.index'))->assertSee('Ancien téléphone rendu');
        $this->get(route('sav.ticket', $sav))->assertOk()->assertSee('Ancien téléphone rendu')->assertSee(self::OLD);
    }

    /** Sans la saisie, le formulaire reviendrait à « Espèces » et cacherait l'erreur. */
    public function test_encaissement_refuse_rend_la_saisie(): void
    {
        $sale = $this->trade($this->deviceIn($this->a, ['sale_price' => 150000]), ['final_price' => 110000], ['payments' => []]);
        $this->actAs($this->gerantA);
        app(ReviewDiscount::class)->handle($this->gerantA, $sale, true);

        $this->from(route('ventes.show', $sale))->followingRedirects()
            ->post(route('ventes.collect', $sale), ['payments' => [['method' => 'mobile_money', 'network' => 'wave', 'reference' => '', 'amount' => 40000]]])
            ->assertOk()->assertSee('"payments":[{"method":"mobile_money","network":"wave","reference":null,"amount":40000}]', false)
            ->assertSee('"payments.0.reference"', false);
        $this->assertSame(SaleStatus::AEncaisser, $sale->fresh()->status);
    }
}
