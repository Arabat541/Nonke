<?php

namespace Tests\Feature;

use App\Actions\Credits\ChangeCreditTerms;
use App\Actions\Credits\ReviewLateCustomer;
use App\Actions\Credits\SignCredit;
use App\Enums\CreditState;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\CashMovement;
use App\Models\CreditPlan;
use App\Models\Payment;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

class CreditSignTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
    }

    private function ready(): CreditPlan
    {
        $this->identify($this->a);

        return $this->prepareCredit($this->creditDevice($this->a));
    }

    private function assertNotSigned(CreditPlan $plan, string $field, callable $sign): void
    {
        try {
            $sign();
            $this->fail("Refus attendu sur {$field}.");
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors);
        }
        $this->assertNull($plan->fresh()->signed_at);
        $this->assertSame(DeviceStatus::Reserve, $plan->device->fresh()->status);
        $this->assertSame(0, Payment::withoutGlobalScopes()->count());
    }

    public function test_signer_encaisse_l_acompte_et_remet_le_telephone(): void
    {
        $plan = $this->signCredit($this->ready());

        $this->assertSame(CreditState::EnCours, $plan->state);
        $this->assertSame(SaleStatus::Payee, $plan->sale->status);
        $this->assertSame('ABG-V00001', $plan->sale->number);
        $this->assertSame(DeviceStatus::Vendu, $plan->device->fresh()->status);
        $this->assertSame('2026-12-26', $plan->withdrawal_ends_on->toDateString());
        $this->assertSame(['acompte'], CashMovement::withoutGlobalScopes()->pluck('type')->map->value->all());
        $this->assertSame(60000, $this->drawer($this->a)['especes']);
        $this->assertSame(90000, $plan->owed());
        $this->assertCreditsHold();
    }

    public function test_signature_renvoyee_deux_fois(): void
    {
        $plan = $this->ready();
        $this->signCredit($plan);
        $this->signCredit($plan);

        $this->assertSame(1, Payment::withoutGlobalScopes()->count());
    }

    public function test_photo_et_acompte_exact_obligatoires(): void
    {
        $plan = $this->ready();
        $sign = fn (int $cash, array $photos) => app(SignCredit::class)->handle($this->vendeurA, $plan, $this->cash($cash), $photos);
        $this->assertNotSigned($plan, 'photos', fn () => $sign(60000, []));
        $this->assertNotSigned($plan, 'photos', fn () => $sign(60000, array_fill(0, 7, 'x.jpg')));
        $this->assertNotSigned($plan, 'payments', fn () => $sign(59999, ['x.jpg']));
        $this->assertNotSigned($plan, 'payments', fn () => $sign(60001, ['x.jpg']));
    }

    public function test_contrat_de_la_veille_refuse(): void
    {
        $plan = $this->ready();
        $this->travelTo('2026-12-24 00:01:00');
        $this->assertNotSigned($plan, 'credit', fn () => $this->signCredit($plan));

        $plan = app(ChangeCreditTerms::class)->handle($this->vendeurA, $plan, $this->creditData($plan->device));
        $this->assertNotNull($this->signCredit($plan)->signed_at);
    }

    public function test_retard_apparu_avant_la_signature(): void
    {
        $this->credit($this->b);
        $this->travelTo('2027-01-23 10:00:00');
        $this->actAs($this->patron);
        $plan = $this->ready();
        $this->assertTrue($plan->awaitsSignature());
        // Échéance de la boutique B avancée d'un jour : le client est en retard au moment de signer.
        CreditPlan::withoutGlobalScopes()->where('shop_id', $this->b->id)->sole()->installments()->withoutGlobalScopes()
            ->where('position', 1)->update(['due_on' => '2027-01-22']);

        $plan = $this->signCredit($plan);
        $this->assertNull($plan->signed_at);
        $this->assertTrue($plan->fresh()->awaitsPatron());
        $this->assertSame(0, $this->drawer($this->a)['especes']);

        $this->actAs($this->patron);
        $plan = app(ReviewLateCustomer::class)->handle($this->patron, $plan, true);
        $this->assertNotNull($this->signCredit($plan)->signed_at);
    }

    public function test_un_reglage_change_ne_touche_pas_un_contrat_signe(): void
    {
        $plan = $this->signCredit($this->ready());
        $contract = $plan->contract;
        app(Settings::class)->setMany(['penalite_valeur' => 10, 'penalite_grace_jours' => 0, 'credit_retractation_jours' => 7, 'credit_duree_max_mois' => 6]);
        $this->travelTo('2027-01-26 10:00:00');
        $plan = $plan->fresh();

        $this->assertSame(300, $plan->penaltiesDue());
        $this->assertSame('2026-12-26', $plan->withdrawal_ends_on->toDateString());
        $this->assertEquals($contract, $plan->contract);
    }
}
