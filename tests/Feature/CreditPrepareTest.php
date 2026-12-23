<?php

namespace Tests\Feature;

use App\Actions\Credits\ChangeCreditTerms;
use App\Actions\Credits\ReviewLateCustomer;
use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\ChangeDiscount;
use App\Actions\Sales\CollectSale;
use App\Actions\Sales\ReviewDiscount;
use App\Enums\CreditState;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPlan;
use App\Models\Payment;
use App\Models\Sale;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

class CreditPrepareTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
    }

    private function assertRefused(string $field, callable $fn): void
    {
        $sales = Sale::withoutGlobalScopes()->count();
        try {
            $fn();
            $this->fail("Refus attendu sur {$field}.");
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors);
        }
        $this->assertSame($sales, Sale::withoutGlobalScopes()->count());
    }

    /** Client de la boutique B avec une échéance en retard. */
    private function lateElsewhere(): void
    {
        $this->credit($this->b);
        $this->travelTo('2027-02-01 10:00:00');
        $this->actAs($this->patron);
        $this->identify($this->a);
    }

    public function test_preparer_reserve_l_appareil_et_etablit_le_contrat(): void
    {
        $this->identify($this->a);
        $device = $this->creditDevice($this->a);
        $case = $this->productIn($this->a, price: 10000);
        $plan = $this->prepareCredit($device, ['accessories' => [['product_id' => $case->id, 'quantity' => 1]], 'deposit' => 64000, 'installment_amount' => 32000]);

        $this->assertSame('ABG-C0001', $plan->number);
        $this->assertSame(CreditState::EnPreparation, $plan->state);
        $this->assertSame(SaleStatus::AEncaisser, $plan->sale->status);
        $this->assertSame(160000, $plan->sale->total);
        $this->assertSame(DeviceStatus::Reserve, $device->fresh()->status);
        $this->assertSame(9, $case->fresh()->quantity);
        $this->assertSame(['23/01/2027', '23/02/2027', '23/03/2027'], array_column($plan->contract['installments'], 'due_on'));
        $this->assertSame([32000, 32000, 32000], $plan->installments->pluck('amount')->all());
        $this->assertSame('complete', $this->customer->fresh()->level->value);
        $this->assertSame(0, Payment::withoutGlobalScopes()->count());
        $this->assertQuantitiesMatchMovements();
        // Ni encaissement ni changement de remise d'une vente ordinaire.
        $this->assertFalse(CollectSale::allowed($this->patron, $plan->sale));
        $this->assertFalse(ChangeDiscount::allowed($this->patron, $plan->sale));
    }

    public function test_acompte_au_franc_pres(): void
    {
        $this->identify($this->a);
        $device = $this->creditDevice($this->a, ['sale_price' => 100001]);
        // 40 % de 100 001 = 40 000,4 : 40 001 au moins.
        $this->assertRefused('deposit', fn () => $this->prepareCredit($device, ['deposit' => 40000]));
        $this->assertRefused('deposit', fn () => $this->prepareCredit($device, ['deposit' => 100001]));

        $this->assertSame(40001, $this->prepareCredit($device, ['deposit' => 40001])->deposit);
    }

    public function test_montant_par_echeance_entre_le_minimum_et_le_solde(): void
    {
        $this->identify($this->a);
        $device = $this->creditDevice($this->a);
        $this->assertRefused('installment_amount', fn () => $this->prepareCredit($device, ['installment_amount' => 29999]));
        $this->assertRefused('installment_amount', fn () => $this->prepareCredit($device, ['installment_amount' => 90001]));
        $this->assertRefused('rhythm', fn () => $this->prepareCredit($device, ['rhythm' => 'annuel']));

        $this->assertSame([50000, 40000], $this->prepareCredit($device, ['installment_amount' => 50000])->installments->pluck('amount')->all());
    }

    public function test_fiche_complete_et_reference_exigees(): void
    {
        $device = $this->creditDevice($this->a);
        $this->customer->update(['address' => null]);
        $this->assertRefused('customer_id', fn () => $this->prepareCredit($device));
        $this->customer->update(['address' => 'Quartier Commerce']);
        $this->assertRefused('customer_id', fn () => $this->prepareCredit($device));
        // La pièce prise par l'autre boutique ne sert pas ici.
        $this->actAs($this->patron);
        $this->identify($this->b);
        $this->assertRefused('customer_id', fn () => $this->prepareCredit($device));

        $this->actAs($this->patron);
        $this->identify($this->a);
        foreach (['reference_name', 'reference_phone', 'reference_link'] as $field) {
            $this->assertRefused($field, fn () => $this->prepareCredit($device, [$field => '']));
        }
        $this->assertRefused('reference_phone', fn () => $this->prepareCredit($device, ['reference_phone' => $this->customer->phone]));
        $this->assertRefused('imei', fn () => $this->prepareCredit($device, ['imei' => '']));
        $this->assertRefused('customer_id', fn () => $this->prepareCredit($device, ['customer_id' => null]));
    }

    public function test_droit_et_boutique(): void
    {
        $this->identify($this->a);
        $device = $this->creditDevice($this->a);
        $this->vendeurA->revokePermissionTo('credits.creer');
        foreach ([$this->vendeurA, $this->vendeurB] as $actor) {
            try {
                $this->prepareCredit($device, [], $actor);
                $this->fail('Droit attendu.');
            } catch (AuthorizationException) {
                $this->assertSame(0, Sale::withoutGlobalScopes()->count());
            }
        }
    }

    public function test_client_en_retard_ailleurs_attend_le_patron(): void
    {
        $this->lateElsewhere();
        $plan = $this->prepareCredit($this->creditDevice($this->a));

        $this->assertTrue($plan->awaitsPatron());
        $this->assertNull($plan->issued_on);
        $this->assertNull($plan->number);
        $this->assertSame(['here' => false, 'elsewhere' => true], $this->customer->lateFlags($this->a->id));
        $this->assertFalse(ReviewLateCustomer::allowed($this->gerantA, $plan));
        $this->assertFalse(ReviewDiscount::allowed($this->gerantA, $plan->sale));

        $this->actAs($this->patron);
        $plan = app(ReviewLateCustomer::class)->handle($this->patron, $plan, true);
        $this->assertTrue($plan->awaitsSignature());
        $this->assertSame('ABG-C0001', $plan->number);
    }

    public function test_echeance_du_jour_pas_encore_en_retard(): void
    {
        $this->credit($this->b);
        $this->travelTo('2027-01-23 18:00:00');
        $this->assertFalse($this->customer->isLateAnywhere());
        $this->travelTo('2027-01-24 08:00:00');
        $this->assertTrue($this->customer->isLateAnywhere());
    }

    public function test_patron_accorde_en_preparant(): void
    {
        $this->lateElsewhere();
        $waiting = $this->prepareCredit($this->creditDevice($this->a), [], $this->patron);
        $this->assertTrue($waiting->awaitsPatron());

        $plan = $this->prepareCredit($this->creditDevice($this->a), ['approve_late' => true], $this->patron);
        $this->assertTrue($plan->awaitsSignature());
        // La case d'un vendeur ne vaut rien.
        $this->assertTrue($this->prepareCredit($this->creditDevice($this->a), ['approve_late' => true])->awaitsPatron());
    }

    public function test_remise_et_retard_demandent_deux_accords(): void
    {
        $this->lateElsewhere();
        $plan = $this->prepareCredit($this->creditDevice($this->a), ['discount' => 30000]);
        $this->assertTrue($plan->awaitsDiscount());

        $this->actAs($this->gerantA);
        app(ReviewDiscount::class)->handle($this->gerantA, $plan->sale, true);
        $plan = $plan->fresh();
        $this->assertSame(SaleStatus::EnAttente, $plan->sale->status);
        $this->assertFalse($plan->awaitsDiscount());
        $this->assertTrue($plan->awaitsPatron());

        $this->actAs($this->patron);
        $this->assertTrue(app(ReviewLateCustomer::class)->handle($this->patron, $plan, true)->awaitsSignature());
    }

    public function test_refus_puis_modification(): void
    {
        $this->identify($this->a);
        $plan = $this->prepareCredit($this->creditDevice($this->a), ['discount' => 30000, 'deposit' => 48000]);
        $this->assertNull($plan->number);
        $this->actAs($this->gerantA);
        app(ReviewDiscount::class)->handle($this->gerantA, $plan->sale, false, 'Trop');
        $this->assertSame(SaleStatus::Refusee, $plan->fresh()->sale->status);

        $this->actAs($this->vendeurA);
        $change = fn (array $data) => app(ChangeCreditTerms::class)->handle($this->vendeurA, $plan->fresh(), $data + $this->creditData($plan->device, ['discount' => 5000]));
        // L'acompte se contrôle sur le nouveau total : 40 % de 145 000 = 58 000.
        $this->assertRefused('deposit', fn () => $change(['deposit' => 57999]));
        $plan = $change(['deposit' => 58000, 'rhythm' => 'hebdomadaire', 'installment_amount' => 7250]);

        $this->assertTrue($plan->awaitsSignature());
        $this->assertSame(145000, $plan->sale->total);
        $this->assertSame(145000, (int) $plan->sale->items()->sum('line_total'));
        $this->assertCount(12, $plan->installments);
        $this->assertSame(87000, (int) $plan->installments->sum('amount'));
    }

    public function test_refaire_le_contrat_garde_le_numero_et_recompte_les_dates(): void
    {
        $this->identify($this->a);
        $plan = $this->prepareCredit($this->creditDevice($this->a));
        $this->travelTo('2026-12-24 09:00:00');
        $plan = app(ChangeCreditTerms::class)->handle($this->vendeurA, $plan, $this->creditData($plan->device));

        $this->assertSame('ABG-C0001', $plan->number);
        $this->assertSame('2027-01-24', $plan->installments->first()->due_on->toDateString());
        $this->assertCount(3, $plan->installments);
        $this->assertSame('24/12/2026', $plan->contract['issued_on']);
    }

    public function test_abandon_rend_les_articles(): void
    {
        $this->identify($this->a);
        $device = $this->creditDevice($this->a);
        $plan = $this->prepareCredit($device);
        app(AbandonSale::class)->handle($this->vendeurA, $plan->sale);

        $this->assertSame(CreditState::Abandonne, $plan->fresh()->state);
        $this->assertSame(DeviceStatus::EnStock, $device->fresh()->status);
        $this->assertFalse(ChangeCreditTerms::allowed($this->vendeurA, $plan->fresh()));
        $this->assertSame(1, CreditPlan::withoutGlobalScopes()->count());
    }
}
