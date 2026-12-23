<?php

namespace Tests\Feature;

use App\Actions\Credits\CancelCreditPayment;
use App\Actions\Credits\RecordCreditPayment;
use App\Actions\Credits\RecordFormalNotice;
use App\Actions\Credits\WaivePenalty;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPayment;
use App\Models\CreditPlan;
use App\Support\CreditMessages;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

class CreditPaymentTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    private CreditPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
        $this->plan = $this->credit($this->a); // 30 000 F les 23 janvier, 23 février et 23 mars
    }

    private function refused(string $field, callable $fn): void
    {
        $count = CreditPayment::withoutGlobalScopes()->count();
        try {
            $fn();
            $this->fail("Refus attendu sur {$field}.");
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors);
        }
        $this->assertSame($count, CreditPayment::withoutGlobalScopes()->count());
        $this->assertCreditsHold();
    }

    private function cancel(CreditPayment $payment, $actor = null): CreditPayment
    {
        $actor ??= $this->patron;
        $this->actAs($actor);

        return app(CancelCreditPayment::class)->handle($actor, $payment, 'Erreur de saisie', CashPlace::Tiroir);
    }

    public function test_aucun_paiement_pendant_la_retractation(): void
    {
        $this->travelTo('2026-12-26 23:00:00');
        $this->refused('amount', fn () => $this->payCredit($this->plan, 1000));
        $this->travelTo('2026-12-27 00:01:00');
        $payment = $this->payCredit($this->plan, 1000);

        $this->assertSame('ABG-E00001', $payment->number);
        $this->assertSame(89000, $payment->balance_after);
        $this->assertSame(61000, $this->drawer($this->a)['especes']);
        $this->assertCreditsHold();
    }

    public function test_penalite_puis_montant_puis_surplus(): void
    {
        $this->travelTo('2027-01-26 10:00:00');
        $payment = $this->payCredit($this->plan, 35000);

        $this->assertSame([300, 34700], [$payment->penalty, $payment->principal]);
        $this->assertSame([30000, 4700, 0], $this->plan->fresh()->installments->pluck('paid_amount')->all());
        $this->assertFalse($this->plan->fresh()->isLate());
        $this->assertCreditsHold();
    }

    public function test_versement_partiel_garde_le_retard(): void
    {
        $this->travelTo('2027-01-26 10:00:00');
        $this->payCredit($this->plan, 200); // moins que la pénalité
        $plan = $this->plan->fresh();
        $this->assertSame([0, 200], [$plan->installments[0]->paid_amount, $plan->installments[0]->penalty_paid]);
        $this->assertSame(100, $plan->penaltiesDue());

        $this->payCredit($plan, 10100);
        $plan = $this->plan->fresh();
        $this->assertTrue($plan->isLate());
        $this->assertSame(20000, $plan->overdueAmount());
        $this->travelTo('2027-02-23 10:00:00');
        $this->assertSame(0, $this->plan->fresh()->penaltiesDue());
        $this->travelTo('2027-02-24 10:00:00');
        // Deuxième mois sur les 20 000 F restants ; l'échéance de février est encore en grâce.
        $this->assertSame(200, $this->plan->fresh()->penaltiesDue());
        $this->assertCreditsHold();
    }

    public function test_montant_au_dessus_du_du_refuse(): void
    {
        $this->travelTo('2027-01-26 10:00:00');
        $this->refused('amount', fn () => $this->payCredit($this->plan, 90301));
        $this->refused('amount', fn () => $this->payCredit($this->plan, 0));
        $this->payCredit($this->plan, 60300);
        $this->refused('amount', fn () => $this->payCredit($this->plan, 60300));
        $this->refused('payments', fn () => app(RecordCreditPayment::class)->handle($this->vendeurA, $this->plan, 1000, $this->cash(999), 'cle-1'));
    }

    public function test_dernier_franc_solde_le_credit(): void
    {
        $this->travelTo('2027-01-10 10:00:00');
        $this->payCredit($this->plan, 89999);
        $this->assertSame(CreditState::EnCours, $this->plan->fresh()->state);
        $this->payCredit($this->plan, 1);
        $plan = $this->plan->fresh();
        $this->assertSame(CreditState::Solde, $plan->state);
        $this->assertNotNull($plan->settled_at);
        $this->refused('amount', fn () => $this->payCredit($plan, 1));
    }

    public function test_autre_boutique_ne_peut_pas_encaisser(): void
    {
        $this->travelTo('2027-01-10 10:00:00');
        $this->expectException(AuthorizationException::class);
        $this->payCredit($this->plan, 1000, $this->vendeurB);
    }

    public function test_annuler_le_dernier_paiement(): void
    {
        $this->travelTo('2027-01-26 10:00:00');
        $first = $this->payCredit($this->plan, 30300);
        $last = $this->payCredit($this->plan, 60000);
        $this->assertSame(CreditState::Solde, $this->plan->fresh()->state);
        $this->assertFalse(CancelCreditPayment::allowed($this->gerantA, $last));
        $this->assertFalse(CancelCreditPayment::allowed($this->patron, $first));
        $this->refused('payment', fn () => $this->cancel($first));

        $this->travelTo('2027-02-10 10:00:00');
        $cancel = $this->cancel($last);
        $plan = $this->plan->fresh();
        $this->assertSame(-60000, $cancel->amount);
        $this->assertSame(60000, $cancel->balance_after);
        $this->assertSame([CreditState::EnCours, 60000], [$plan->state, $plan->owed()]);
        $this->refused('payment', fn () => $this->cancel($last));

        // Le premier devient le dernier ; la pénalité revient comme s'il n'avait pas été payé.
        $this->cancel($first);
        $this->assertSame(90300, $this->plan->fresh()->owed());
        $this->assertSame(60000, $this->drawer($this->a)['especes']);
        $this->assertCreditsHold();
    }

    public function test_annulation_refusee_au_gerant(): void
    {
        $this->travelTo('2027-01-10 10:00:00');
        $payment = $this->payCredit($this->plan, 1000);
        $this->expectException(AuthorizationException::class);
        $this->cancel($payment, $this->gerantA);
    }

    public function test_patron_reduit_une_penalite(): void
    {
        $this->travelTo('2027-02-24 10:00:00'); // 600 F
        $this->actAs($this->patron);
        $installment = $this->plan->fresh()->installments[0];
        $waive = fn (int $amount, $actor = null) => app(WaivePenalty::class)->handle($actor ?? $this->patron, $installment, $amount, 'Geste');
        $this->refused('amount', fn () => $waive(601));
        $waive(400);
        $this->assertSame(200, $this->plan->fresh()->penaltiesDue());
        $this->refused('amount', fn () => $waive(201));

        $this->travelTo('2027-03-24 10:00:00'); // un mois de plus sur janvier (300) et deux sur février (600)
        $this->assertSame(200 + 300 + 600, $this->plan->fresh()->penaltiesDue());

        $this->expectException(AuthorizationException::class);
        $waive(1, $this->gerantA);
    }

    public function test_defaut_et_mise_en_demeure(): void
    {
        // Deux échéances impayées depuis longtemps ne suffisent pas.
        $this->travelTo('2027-03-23 10:00:00');
        $this->assertFalse($this->plan->fresh()->isInDefault());
        $this->actAs($this->gerantA);
        $this->refused('credit', fn () => app(RecordFormalNotice::class)->handle($this->gerantA, $this->plan));

        $this->travelTo('2027-03-24 10:00:00');
        $this->assertTrue($this->plan->fresh()->isInDefault());
        $plan = app(RecordFormalNotice::class)->handle($this->gerantA, $this->plan);
        $this->assertSame('2027-03-31', $plan->noticeEndsOn()->toDateString());
        $this->assertStringContainsString('31/03/2027', CreditMessages::notice($plan));

        // Renvoyée, elle ne repousse pas le délai.
        $this->travelTo('2027-03-28 10:00:00');
        $this->assertSame('2027-03-31', app(RecordFormalNotice::class)->handle($this->gerantA, $plan)->noticeEndsOn()->toDateString());

        // Régularisé : plus d'alerte, la trace reste.
        $this->payCredit($plan, $plan->fresh()->overdueAmount());
        $this->assertFalse($plan->fresh()->isInDefault());
        $this->assertNotNull($plan->fresh()->formal_notice_at);
    }

    public function test_defaut_d_un_credit_court_apres_sa_derniere_date(): void
    {
        $this->travelTo('2026-12-23 11:00:00');
        $plan = $this->signCredit($this->prepareCredit($this->creditDevice($this->a), ['installment_amount' => 45000]));
        $this->assertLessThan(CreditPlan::DEFAULT_INSTALLMENTS, $plan->installments->count());
        $last = $plan->installments->max('due_on');

        // Dernière date non passée : en retard de plus de quinze jours, mais pas en défaut.
        $this->travelTo($last->setTime(10, 0));
        $this->assertGreaterThan(15, $plan->fresh()->daysLate());
        $this->assertFalse($plan->fresh()->isInDefault());

        $this->travelTo($last->addDay()->setTime(10, 0));
        $this->assertTrue($plan->fresh()->isInDefault());
        $this->actAs($this->gerantA);
        $plan = app(RecordFormalNotice::class)->handle($this->gerantA, $plan);
        $message = CreditMessages::notice($plan);
        $this->assertStringContainsString('tout le solde restant dû', $message);
        $this->assertStringNotContainsString('restitution', $message);
        $this->get(route('credits.show', $plan))->assertOk()->assertSee('Client en défaut')->assertDontSee('ne reprend pas le téléphone');
        $this->get(route('dashboard'))->assertOk()->assertViewHas('credits', fn (array $c) => $c['inDefault'] >= 1);

        // Délai terminé : l'écran rappelle ce que la boutique peut faire.
        $this->travel(8)->days();
        $this->get(route('credits.show', $plan))->assertSee('ne reprend pas le téléphone');

        // Tout payé : plus de défaut.
        $this->payCredit($plan, $plan->fresh()->overdueAmount());
        $this->assertFalse($plan->fresh()->isInDefault());
    }

    public function test_un_paiement_unique_attend_aussi_quinze_jours(): void
    {
        $this->travelTo('2026-12-23 11:00:00');
        $plan = $this->signCredit($this->prepareCredit($this->creditDevice($this->a), ['installment_amount' => 90000]));
        $this->assertCount(1, $plan->installments);
        $due = $plan->installments->first()->due_on;
        $this->travelTo($due->addDays(14)->setTime(10, 0));
        $this->assertFalse($plan->fresh()->isInDefault());
        $this->travelTo($due->addDays(15)->setTime(10, 0));
        $this->assertTrue($plan->fresh()->isInDefault());
    }

    public function test_defaut_journalier_attend_quinze_jours(): void
    {
        $this->travelTo('2026-12-23 11:00:00');
        $plan = $this->signCredit($this->prepareCredit($this->creditDevice($this->a), ['rhythm' => 'journalier', 'installment_amount' => 1035]));
        $this->travelTo('2027-01-10 10:00:00'); // première échéance le 27 décembre : 14 jours
        $this->assertFalse($plan->fresh()->isInDefault());
        $this->travelTo('2027-01-11 10:00:00');
        $this->assertTrue($plan->fresh()->isInDefault());
    }

    public function test_messages_whatsapp(): void
    {
        $this->travelTo('2027-01-26 10:00:00');
        $plan = $this->plan->fresh();
        $this->assertStringContainsString('30 300 FCFA', CreditMessages::reminder($plan));

        $reference = CreditMessages::reference($plan);
        $this->assertStringContainsString('Awa Koné', $reference);
        $this->assertDoesNotMatchRegularExpression('/\d|dette|crédit|retard|pay|FCFA/i', str_replace($plan->shop->displayName(), '', $reference));
        $this->assertStringStartsWith('https://wa.me/2250505050505?text=', CreditMessages::link($plan->reference_phone, $reference));
    }
}
