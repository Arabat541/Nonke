<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\Credits\WithdrawCredit;
use App\Actions\Sales\CancelSale;
use App\Actions\Stock\RecordPurchase;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\CreditPlan;
use App\Models\Device;
use App\Models\Supplier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

class CreditEndTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
    }

    private function withdraw(CreditPlan $plan, $actor, CashPlace $place = CashPlace::Tiroir): void
    {
        $this->actAs($actor);
        app(WithdrawCredit::class)->handle($actor, $plan->sale, WithdrawCredit::REASON, $place);
    }

    private function afterSale(CreditPlan $plan): AfterSale
    {
        $this->actAs($this->gerantA);

        return app(OpenAfterSale::class)->handle($this->gerantA, $plan->device, 'Écran noir', (string) Str::uuid());
    }

    public function test_retractation_le_dernier_jour(): void
    {
        $plan = $this->credit($this->a);
        $this->travelTo('2026-12-26 19:00:00');
        $this->withdraw($plan, $this->gerantA);
        $plan = $plan->fresh();

        $this->assertSame(CreditState::Retracte, $plan->state);
        $this->assertSame(SaleStatus::Annulee, $plan->sale->status);
        $this->assertSame(DeviceStatus::EnStock, $plan->device->status);
        $this->assertSame(150000, $plan->device->sale_price);
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->assertSame(0, $plan->sale->netPaid());
        $this->assertSame(0, $plan->owed());
        $this->assertCreditsHold();
    }

    public function test_retractation_hors_delai_ou_sans_droit(): void
    {
        $plan = $this->credit($this->a);
        foreach ([$this->vendeurA, $this->gerantB] as $actor) {
            try {
                $this->withdraw($plan, $actor);
                $this->fail('Droit attendu.');
            } catch (AuthorizationException) {
                $this->assertSame(CreditState::EnCours, CreditPlan::withoutGlobalScopes()->find($plan->id)->state);
            }
        }

        $this->travelTo('2026-12-27 08:00:00');
        $this->expectException(AuthorizationException::class);
        $this->withdraw($plan, $this->patron);
    }

    public function test_annulation_rend_tout_penalites_comprises(): void
    {
        $plan = $this->credit($this->a);
        $this->travelTo('2027-01-26 10:00:00');
        $this->assertSame(300, $this->payCredit($plan, 30300)->penalty);
        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $plan->fresh()->sale, 'Erreur');
        $plan = $plan->fresh();

        $this->assertSame(CreditState::Annule, $plan->state);
        $this->assertSame(0, $plan->sale->netPaid());
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->travelTo('2027-06-01 10:00:00');
        $this->assertFalse($this->customer->isLateAnywhere());
        $this->assertCreditsHold();
    }

    public function test_remboursement_sav_rend_le_verse_sur_le_prix_moins_les_accessoires(): void
    {
        $case = $this->productIn($this->a, price: 10000);
        $plan = $this->credit($this->a, [
            'accessories' => [['product_id' => $case->id, 'quantity' => 1]], 'deposit' => 64000, 'installment_amount' => 32000,
        ]);
        $this->travelTo('2027-01-26 10:00:00');
        $this->payCredit($plan, 32320); // pénalité de 320 F, non rendue
        $afterSale = $this->afterSale($plan->fresh());
        $this->assertSame(86000, $afterSale->refundableAmount());
        app(RefundAfterSale::class)->handle($this->gerantA, $afterSale, CashPlace::Tiroir, CashBucket::Especes, null);

        $plan = $plan->fresh();
        $this->assertSame(CreditState::Rembourse, $plan->state);
        $this->assertSame(0, $plan->owed());
        $this->assertSame(10320, $this->drawer($this->a)['especes']);
        $this->assertSame(DeviceStatus::AReparer, $plan->device->status);
        $this->assertCreditsHold();
    }

    public function test_echange_suit_le_contrat(): void
    {
        $plan = $this->credit($this->a);
        $old = $plan->device;
        $replacement = $this->creditDevice($this->a, ['sale_price' => 170000]);
        app(ExchangeDevice::class)->handle($this->gerantA, $this->afterSale($plan), $replacement->imei, $this->cash(20000), (string) Str::uuid());
        $plan = $plan->fresh();

        $this->assertSame($replacement->id, $plan->device_id);
        $this->assertSame(CreditState::EnCours, $plan->state);
        $this->assertSame(90000, $plan->owed());
        // L'ancien n'est plus tenu par le crédit, le remplaçant si.
        $this->assertNull(CreditPlan::unpaidOn($old));
        $this->assertNotNull(CreditPlan::unpaidOn($replacement));

        $second = $this->afterSale($plan);
        $this->assertSame(80000, $second->refundableAmount());
        $this->assertCreditsHold();
    }

    public function test_un_telephone_non_solde_ne_revient_pas_en_stock(): void
    {
        $plan = $this->credit($this->b);
        $imei = $plan->device->imei;
        $this->actAs($this->patron);
        $supplier = Supplier::factory()->create();
        $sold = $this->creditDevice($this->a);
        $purchase = fn ($actor) => app(RecordPurchase::class)->handle($actor, [
            'shop_id' => $this->a->id, 'supplier_id' => $supplier->id, 'purchased_on' => today()->toDateString(), 'settlement' => ['mode' => 'credit'],
            'idempotency_key' => (string) Str::uuid(),
            'devices' => [['imei' => $imei, 'phone_model_id' => $sold->phone_model_id, 'condition' => 'occasion', 'acquisition_cost' => 50000]],
        ]);

        $tries = [
            fn () => $this->trade($sold, ['imei' => $imei]),
            fn () => $purchase($this->patron),
        ];
        foreach ($tries as $index => $try) {
            try {
                $try();
                $this->fail('Refus attendu.');
            } catch (StockRuleViolation $e) {
                $message = implode(' ', $e->errors);
                $this->assertStringContainsString('vendu à crédit', $message);
                // Le nom de la boutique, au patron seulement.
                $index === 0 ? $this->assertStringNotContainsString('Beta', $message) : $this->assertStringContainsString('Beta', $message);
            }
            $this->actAs($this->patron);
        }
        $this->assertSame(DeviceStatus::Vendu, Device::withoutGlobalScopes()->where('imei', $imei)->sole()->status);

        // Soldé, il redevient un téléphone comme un autre.
        $this->travelTo('2026-12-28 10:00:00');
        $this->payCredit($plan, 90000);
        $this->assertSame('vendu', $this->deviceByImei($imei)->status->value);
        $this->assertNotNull($this->trade($sold, ['imei' => $imei])->number);
    }

    public function test_client_avec_credit_ne_s_archive_pas(): void
    {
        $plan = $this->credit($this->b);
        $this->actAs($this->patron);
        $this->patch(route('clients.archive', $this->customer))->assertSessionHasErrors('customer');
        $this->assertFalse($this->customer->fresh()->isArchived());

        $this->withdraw($plan, $this->patron);
        $this->patch(route('clients.archive', $this->customer))->assertSessionHasNoErrors();
        $this->assertTrue($this->customer->fresh()->isArchived());
    }
}
