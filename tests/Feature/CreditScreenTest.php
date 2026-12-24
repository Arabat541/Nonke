<?php

namespace Tests\Feature;

use App\Models\CreditPayment;
use App\Models\CreditPlan;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

class CreditScreenTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
    }

    private function payment(int $amount): array
    {
        return ['amount' => $amount, 'payments' => $this->cash($amount), 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_preparer_a_l_ecran(): void
    {
        $device = $this->creditDevice($this->a);
        $this->identify($this->a);
        $this->customer->update(['address' => null]);
        $this->actAs($this->vendeurA);
        $this->get(route('credits.create'))->assertOk()->assertSee('23\/01\/2027', false);
        $this->getJson(route('clients.credit', $this->customer))->assertOk()
            ->assertJson(['address' => null, 'late' => ['here' => false, 'elsewhere' => false], 'identity' => ['expired' => false]]);

        $this->post(route('credits.store'), $this->creditData($device))->assertSessionHasErrors('customer_id');
        $this->post(route('credits.store'), ['deposit' => 1000, 'address' => 'Quartier Plateau'] + $this->creditData($device))->assertSessionHasErrors('deposit');
        $this->post(route('credits.store'), $this->creditData($device))->assertSessionHasNoErrors();
        $this->assertSame('Quartier Plateau', $this->customer->fresh()->address);

        $plan = CreditPlan::sole();
        $this->get(route('credits.show', $plan))->assertOk()->assertSee('Imprimer le contrat')->assertSee('Modifier le crédit');
        $this->get(route('credits.edit', $plan))->assertOk();
        $this->patch(route('credits.update', $plan), ['deposit' => 75000, 'installment_amount' => 25000] + $this->creditData($device))->assertSessionHasNoErrors();
        $this->assertSame(75000, $plan->fresh()->deposit);
        $this->get(route('credits.index', ['onglet' => 'signer']))->assertOk()->assertSee('ABG-C0001');
        $this->get(route('ventes.show', $plan->sale))->assertOk()->assertSee('Vente à crédit')->assertDontSee('Encaisser');
    }

    public function test_contrat_a_refaire_en_un_clic(): void
    {
        $this->identify($this->a);
        $plan = $this->prepareCredit($this->creditDevice($this->a));
        $this->travelTo('2026-12-30 09:00:00');
        $this->get(route('credits.show', $plan))->assertOk()->assertSee('Contrat à refaire')->assertDontSee('Imprimer le contrat');
        $this->post(route('credits.refresh', $plan))->assertSessionHasNoErrors();
        $this->assertSame('30/12/2026', $plan->fresh()->contract['issued_on']);
        // Du 30 novembre au 28 février : 12 semaines ; le montant suit le minimum du jour.
        $this->get(route('credits.show', $plan))->assertSee('Imprimer le contrat');
    }

    public function test_fiche_selon_l_etat_et_le_role(): void
    {
        $plan = $this->credit($this->a);
        $show = fn ($user) => tap($this, fn () => $this->actAs($user))->get(route('credits.show', $plan))->assertOk();
        $show($this->vendeurA)->assertSee('Délai de rétractation')->assertDontSee('Le client se rétracte')->assertDontSee('Encaisser un paiement');
        $show($this->gerantA)->assertSee('Le client se rétracte');
        $this->get(route('ventes.index'))->assertSee('Crédit en cours')->assertDontSee('Payée');

        $this->travelTo('2027-03-24 10:00:00');
        $show($this->vendeurA)->assertSee('Client en défaut')->assertSee('Encaisser un paiement')->assertSee('Contacter la référence')
            ->assertDontSee('Envoyer la mise en demeure')->assertDontSee('Réduire la pénalité');
        $show($this->gerantA)->assertSee('Envoyer la mise en demeure');
        $this->post(route('credits.notice', $plan))->assertRedirectContains('https://wa.me/225'.$this->customer->phone);
        $show($this->patron)->assertSee('Réduire la pénalité')->assertSee('Mise en demeure envoyée');

        $installment = $plan->installments()->first();
        $this->patch(route('credits.waive', [$plan, $installment]), ['amount' => 100, 'reason' => 'Geste'])->assertSessionHasNoErrors();
        $this->assertSame(100, $installment->fresh()->penalty_waived);
        $this->get(route('credits.index'))->assertOk()->assertSee('En défaut')->assertSee('60 jours de retard');
        $this->assertTask($this->get(route('dashboard'))->assertOk(), 1, 'Client en défaut');
        $this->get(route('journal.index', ['log_name' => 'credit']))->assertOk()->assertSee('Mise en demeure envoyée')->assertSee('Pénalité réduite');
    }

    public function test_payer_solder_et_annuler_a_l_ecran(): void
    {
        $plan = $this->credit($this->a);
        $this->post(route('credits.pay', $plan), $this->payment(1000))->assertSessionHasErrors('amount');
        $this->travelTo('2027-01-10 10:00:00');
        $this->post(route('credits.pay', $plan), $this->payment(90000))->assertSessionHasNoErrors();
        $this->get(route('credits.show', $plan))->assertOk()->assertSee('Attestation de fin de paiement')->assertDontSee('Annuler ce paiement');
        $payment = CreditPayment::sole();

        $this->patch(route('credits.payments.cancel', [$plan, $payment]), ['reason' => 'Erreur'])->assertForbidden();
        $this->actAs($this->patron);
        $this->get(route('credits.show', $plan))->assertSee('Annuler ce paiement');
        $this->patch(route('credits.payments.cancel', [$plan, $payment]), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->patch(route('credits.payments.cancel', [$plan, $payment]), ['reason' => 'Erreur', 'place' => 'tiroir'])->assertSessionHasNoErrors();
        $this->assertTrue($plan->fresh()->isRunning());
        $this->get(route('credits.show', $plan))->assertOk()->assertSee('Annulation');
        $this->assertCreditsHold();
    }

    public function test_patron_en_vue_toutes_encaisse_dans_la_boutique_du_credit(): void
    {
        $this->identify($this->b);
        $plan = $this->prepareCredit($this->creditDevice($this->b));
        $this->actAs($this->patron);
        $this->get(route('credits.create'))->assertOk()->assertSee('Choisissez la boutique');
        $this->post(route('credits.sign', $plan), ['payments' => $this->cash(60000), 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertSessionHasNoErrors();
        $this->travelTo('2027-01-10 10:00:00');
        $this->post(route('credits.pay', $plan), $this->payment(30000))->assertSessionHasNoErrors();

        $this->assertSame(90000, $this->drawer($this->b)['especes']);
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->assertCreditsHold();
    }

    public function test_retard_ailleurs_a_l_ecran(): void
    {
        $this->credit($this->b);
        $this->travelTo('2027-02-01 10:00:00');
        $this->actAs($this->patron);
        $this->identify($this->a);
        $this->actAs($this->vendeurA);
        $this->getJson(route('clients.credit', $this->customer))->assertJson(['late' => ['here' => false, 'elsewhere' => true]]);
        $this->get(route('clients.show', $this->customer))->assertOk()->assertSee('En retard dans une autre boutique')
            ->assertDontSee('BBB-')->assertDontSee('Beta')->assertDontSee(fcfa(30000));

        $plan = $this->prepareCredit($this->creditDevice($this->a));
        $this->get(route('credits.show', $plan))->assertOk()->assertSee('accord du patron')->assertDontSee('Accorder le crédit')->assertDontSee('BBB-');
        $this->post(route('credits.review', $plan), ['decision' => 'accepter'])->assertForbidden();

        $this->actAs($this->patron);
        $this->assertTask($this->get(route('dashboard')), 1, 'Crédit à accorder');
        $this->get(route('credits.show', $plan))->assertSee('Accorder le crédit');
        $this->post(route('credits.review', $plan), ['decision' => 'accepter'])->assertSessionHasNoErrors();
        $this->assertTrue($plan->fresh()->awaitsSignature());
    }

    public function test_onglets_et_recherche(): void
    {
        $plan = $this->credit($this->a);
        $this->get(route('credits.index'))->assertOk()->assertSee('Aucun client en retard');
        $this->get(route('credits.index', ['onglet' => 'semaine']))->assertDontSee('ABG-C0001');
        $this->travelTo('2027-01-20 10:00:00');
        $this->get(route('credits.index', ['onglet' => 'semaine']))->assertSee('ABG-C0001');
        foreach (['ABG-C0001', $this->customer->name, substr($plan->device->imei, -6)] as $q) {
            $this->get(route('credits.index', ['q' => $q]))->assertOk()->assertSee('ABG-C0001');
        }
        $this->get(route('credits.index', ['q' => 'introuvable']))->assertSee('Aucun crédit ne correspond');
        $this->get(route('ventes.index', ['onglet' => 'toutes', 'type' => 'credit']))->assertSee('ABG-V00001');
        $this->get(route('ventes.index', ['onglet' => 'toutes', 'type' => 'vente']))->assertDontSee('ABG-V00001');
    }

    public function test_sans_droit_de_creer(): void
    {
        $plan = $this->credit($this->a);
        $this->vendeurA->revokePermissionTo('credits.creer');
        $this->get(route('credits.create'))->assertForbidden();
        $this->get(route('credits.contract', $plan))->assertForbidden();
        $this->get(route('ventes.create'))->assertOk()->assertDontSee(route('credits.create'));
        $this->get(route('credits.show', $plan))->assertOk()->assertDontSee('CI-0001');
        $this->travelTo('2027-01-10 10:00:00');
        $this->post(route('credits.pay', $plan), $this->payment(30000))->assertSessionHasNoErrors();
    }

    public function test_une_autre_boutique_ne_voit_rien(): void
    {
        $plan = $this->credit($this->a);
        $this->travelTo('2027-01-26 10:00:00');
        $payment = $this->payCredit($plan, 1000);
        $installment = $plan->installments()->first();
        $this->actAs($this->gerantB);
        $this->get(route('credits.index', ['q' => 'ABG']))->assertOk()->assertDontSee('ABG-C0001');
        foreach (['credits.show', 'credits.edit', 'credits.contract', 'credits.settled'] as $route) {
            $this->get(route($route, $plan))->assertNotFound();
        }
        $this->get(route('credits.payments.ticket', [$plan, $payment]))->assertNotFound();
        $this->post(route('credits.pay', $plan), $this->payment(1000))->assertNotFound();
        $this->patch(route('credits.withdraw', $plan))->assertNotFound();
        $this->post(route('credits.notice', $plan))->assertNotFound();
        $this->patch(route('credits.waive', [$plan, $installment]))->assertNotFound();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Crédit en retard')->assertDontSee('Crédits en retard');

        // Le patron qui consulte B non plus.
        $this->actAs($this->patron);
        $this->withSession([ShopContext::SESSION_KEY => $this->b->id])->get(route('credits.show', $plan))->assertNotFound();
    }
}
