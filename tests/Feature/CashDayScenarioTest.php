<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\Cash\ApproveRecurringExpense;
use App\Actions\Cash\CloseCash;
use App\Actions\Cash\CollectSafe;
use App\Actions\Cash\CountCash;
use App\Actions\Cash\ReviewCashCount;
use App\Actions\Sales\CancelSale;
use App\Actions\Stock\RecordPurchase;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashClosingStatus;
use App\Enums\CashPlace;
use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\ExpenseRhythm;
use App\Enums\PaymentKind;
use App\Enums\SupplierPaymentSource;
use App\Models\Accessory;
use App\Models\CashClosing;
use App\Models\CashMovement;
use App\Models\Payment;
use App\Models\PhoneModel;
use App\Models\RecurringExpense;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

/** Fin d'étape 5 : la caisse du jour tombe juste sur des données d'essai, remboursement de SAV compris. */
class CashDayScenarioTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->gerantA->givePermissionTo('stock.acheter', 'fournisseurs.payer');
    }

    /** Comptage par le vendeur, vérification par le gérant, clôture par le vendeur. */
    private function closeDay(array $counted): CashClosing
    {
        $this->actAs($this->vendeurA);
        $closing = app(CountCash::class)->handle($this->vendeurA, $this->a->id, $counted);
        $this->assertSame(array_sum($counted), array_sum($closing->expected));
        $this->assertSame(0, array_sum(array_map('abs', $closing->differences)));

        $this->actAs($this->gerantA);
        $closing = app(ReviewCashCount::class)->handle($this->gerantA, $closing, true);
        $this->assertSame(CashClosingStatus::Verifiee, $closing->status);

        $this->actAs($this->vendeurA);

        return app(CloseCash::class)->handle($this->vendeurA, $closing);
    }

    private function zero(array $balances): array
    {
        return array_fill_keys(array_keys($balances), 0);
    }

    private function buckets(array $amounts): array
    {
        return array_merge(array_fill_keys(array_column(CashBucket::cases(), 'value'), 0), $amounts);
    }

    public function test_une_journee_d_essai_tombe_juste(): void
    {
        // Jour 1 : deux téléphones vendus en espèces (garantie 30 jours), caisse clôturée → le coffre est alimenté.
        $this->travelTo('2026-12-21 10:00:00');
        $p1 = $this->deviceIn($this->a, ['sale_price' => 80000]);
        $p2 = $this->deviceIn($this->a, ['sale_price' => 250000]);
        $this->sell(['warranty_days' => 30, 'imeis' => [$p1->imei], 'payments' => [['method' => 'especes', 'amount' => 80000]]]);
        $this->sell(['warranty_days' => 30, 'imeis' => [$p2->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);

        $this->travelTo('2026-12-21 19:00:00');
        $previous = $this->closeDay(['especes' => 330000]);
        $this->assertSame(CashClosingStatus::Cloturee, $previous->status);
        $this->assertSame($this->zero($this->drawer($this->a)), $this->drawer($this->a));
        $this->assertSame($this->buckets(['especes' => 330000]), $this->safe($this->a));

        // Jour 2.
        $this->travelTo('2026-12-22 09:00:00');
        $cable = $this->productIn($this->a, quantity: 10, cost: 1500, price: 3000);
        $rent = RecurringExpense::create([
            'shop_id' => $this->a->id, 'label' => 'Électricité', 'planned_amount' => 20000,
            'rhythm' => ExpenseRhythm::Mensuel, 'next_due_on' => '2026-12-22', 'approvable_by_manager' => true,
        ]);

        // Arrivage payé au fournisseur depuis le coffre.
        $this->actAs($this->gerantA);
        $supplier = Supplier::factory()->create(['name' => 'Grossiste Adjamé']);
        $purchase = app(RecordPurchase::class)->handle($this->gerantA, [
            'shop_id' => $this->a->id, 'supplier_id' => $supplier->id, 'invoice_number' => 'F-100',
            'purchased_on' => '2026-12-22', 'idempotency_key' => (string) Str::uuid(),
            'devices' => [['phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => '490154203237518', 'condition' => 'occasion', 'acquisition_cost' => 200000]],
            'accessories' => [['accessory_id' => Accessory::factory()->create()->id, 'quantity' => 10, 'unit_cost' => 1500]],
        ]);
        $this->assertSame(215000, $purchase->total);
        app(RecordSupplierPayment::class)->handle(
            $this->gerantA, $supplier, $this->a->id, SupplierPaymentSource::Caisse, CashPlace::Coffre, CashBucket::Especes,
            215000, null, null, null, $purchase, (string) Str::uuid(),
        );
        $this->assertSame($this->buckets(['especes' => 115000]), $this->safe($this->a));
        $this->assertSame(0, $purchase->fresh()->remaining());

        // Vente espèces + Wave (un téléphone et deux câbles).
        $p3 = $this->deviceIn($this->a, ['sale_price' => 300000]);
        $this->sell(['imeis' => [$p3->imei], 'accessories' => [['product_id' => $cable->id, 'quantity' => 2]], 'payments' => [
            ['method' => 'especes', 'amount' => 106000],
            ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'WAVE-1', 'amount' => 200000],
        ]]);

        // Vente d'un câble annulée par le patron, remboursée depuis le tiroir.
        $cancelled = $this->sell(['accessories' => [['product_id' => $cable->id, 'quantity' => 1]], 'payments' => [['method' => 'especes', 'amount' => 3000]]]);
        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $cancelled, 'Erreur de caisse', CashPlace::Tiroir);
        $this->assertSame($this->buckets(['especes' => 106000, 'wave' => 200000]), $this->drawer($this->a));

        // Dépense récurrente approuvée par le gérant, au montant prévu, depuis le tiroir.
        $this->actAs($this->gerantA);
        app(ApproveRecurringExpense::class)->handle($this->gerantA, $rent, CashPlace::Tiroir, CashBucket::Especes, 20000, null, '2026-12-22');

        // SAV remboursé : le téléphone vendu 80 000 la veille.
        $this->actAs($this->vendeurA);
        $refunded = app(OpenAfterSale::class)->handle($this->vendeurA, $p1->fresh(), 'Écran noir', (string) Str::uuid());
        $this->actAs($this->gerantA);
        app(RefundAfterSale::class)->handle($this->gerantA, $refunded, CashPlace::Tiroir, CashBucket::Especes, null);

        // Échange : le téléphone à 250 000 contre un à 280 000, complément 30 000 en espèces et Wave.
        $p4 = $this->deviceIn($this->a, ['sale_price' => 280000]);
        $this->actAs($this->vendeurA);
        $exchanged = app(OpenAfterSale::class)->handle($this->vendeurA, $p2->fresh(), 'Ne charge plus', (string) Str::uuid());
        $this->actAs($this->gerantA);
        $exchanged = app(ExchangeDevice::class)->handle($this->gerantA, $exchanged, $p4->imei, [
            ['method' => 'especes', 'amount' => 10000],
            ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'WAVE-2', 'amount' => 20000],
        ], (string) Str::uuid());
        $this->assertSame(30000, $exchanged->complement);
        foreach ([$p1, $p2] as $returned) {
            $returned->refresh();
            $this->assertSame(DeviceStatus::AReparer, $returned->status);
            $this->assertSame(DeviceCondition::Occasion, $returned->condition);
            $this->assertNull($returned->sale_price);
        }
        $this->assertSame(DeviceStatus::Vendu, $p4->fresh()->status);

        // Tiroir calculé : espèces 106 000 − 20 000 − 80 000 + 10 000 ; Wave 200 000 + 20 000.
        $expected = ['especes' => 16000, 'wave' => 220000];
        $this->assertSame($this->buckets($expected), $this->drawer($this->a));

        // Comptage = calculé par poche, vérification par le gérant, clôture.
        $this->travelTo('2026-12-22 19:00:00');
        $closing = $this->closeDay($expected);
        $this->assertSame(CashClosingStatus::Cloturee, $closing->status);
        $this->assertEquals($expected, $closing->expected);
        $this->assertSame($this->zero($this->drawer($this->a)), $this->drawer($this->a));
        $this->assertSame($this->buckets(['especes' => 330000 - 215000 + 16000, 'wave' => 220000]), $this->safe($this->a));

        // Collecte du patron : le coffre est vide.
        $this->actAs($this->patron);
        app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 131000, 'wave' => 220000], null);
        $this->assertSame($this->zero($this->safe($this->a)), $this->safe($this->a));
        $this->assertSame($this->zero($this->drawer($this->a)), $this->drawer($this->a));

        $this->assertPaymentsMatchCashLines();
        $this->assertQuantitiesMatchMovements();
        $this->assertSame(10 - 2, $cable->fresh()->quantity);
    }

    private function assertPaymentsMatchCashLines(): void
    {
        $payments = Payment::withoutGlobalScopes()->get();
        // Jour 1 : 2 encaissements ; jour 2 : 3 encaissements, 1 remboursement d'annulation, 1 remboursement SAV, 2 parts du complément.
        $this->assertSame(9, $payments->count());
        $this->assertSame($payments->count(), CashMovement::withoutGlobalScopes()->where('source_type', 'payment')->count());

        foreach ($payments as $payment) {
            $line = CashMovement::withoutGlobalScopes()->where('source_type', 'payment')->where('source_id', $payment->id)->sole();
            $signed = $payment->kind === PaymentKind::Remboursement ? -$payment->amount : $payment->amount;
            $this->assertSame($signed, $line->amount, "Paiement {$payment->id}");
            $this->assertSame(CashBucket::of($payment->method, $payment->network), $line->bucket);
            $this->assertSame($payment->reference, $line->reference);
        }
    }
}
