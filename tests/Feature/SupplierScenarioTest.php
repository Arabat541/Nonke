<?php

namespace Tests\Feature;

use App\Actions\Cash\CloseCash;
use App\Actions\Cash\CountCash;
use App\Actions\Cash\ReviewCashCount;
use App\Actions\Suppliers\AnswerSupplierReturnLine;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashClosingStatus;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\PurchaseState;
use App\Enums\SupplierPaymentSource;
use App\Enums\SupplierReturnOutcome;
use App\Enums\SupplierReturnStatus;
use App\Models\Accessory;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Support\SupplierAccount;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSupplierReturns;
use Tests\TestCase;

/** Fin d'étape 6 : une facture à crédit payée en deux fois, puis un avoir ; compte, stock et caisse tombent justes. */
class SupplierScenarioTest extends TestCase
{
    use BuildsSupplierReturns, RefreshDatabase;

    public function test_un_credit_paye_en_deux_fois_puis_un_avoir(): void
    {
        $this->setUpSupplierReturns();
        $this->gerantA->givePermissionTo('stock.acheter', 'fournisseurs.payer');
        $this->travelTo('2026-12-23 09:00:00');
        $float = 200000;
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, $float);

        // 4 appareils à 100 000 et 10 accessoires à 1 500, à crédit.
        $model = PhoneModel::factory()->create();
        $imeis = ['350000000000101', '350000000000102', '350000000000103', '350000000000104'];
        $purchase = $this->purchaseOf($this->grossiste, 0, [
            'devices' => array_map(fn (string $imei) => [
                'phone_model_id' => $model->id, 'imei' => $imei, 'condition' => 'occasion', 'acquisition_cost' => 100000, 'sale_price' => 130000,
            ], $imeis),
            'accessories' => [['accessory_id' => Accessory::factory()->create()->id, 'quantity' => 10, 'unit_cost' => 1500, 'sale_price' => 3000]],
        ], $this->gerantA);
        $this->assertSame(415000, $purchase->total);
        $this->assertAccount($purchase->id, 415000, 0);
        $this->assertSame($float, $this->drawer($this->a)['especes']);

        // 150 000 depuis le tiroir par le gérant.
        $this->actAs($this->gerantA);
        app(RecordSupplierPayment::class)->handle(
            $this->gerantA, $this->grossiste, $this->a->id, SupplierPaymentSource::Caisse, CashPlace::Tiroir, CashBucket::Especes,
            150000, null, null, null, $purchase, (string) Str::uuid(),
        );
        $this->assertAccount($purchase->id, 265000, 0);
        $this->assertSame($float - 150000, $this->drawer($this->a)['especes']);

        // 165 000 hors caisse par le patron : la caisse ne bouge pas.
        $this->payOutside($purchase, 165000);
        $this->assertAccount($purchase->id, 100000, 0);
        $this->assertSame($float - 150000, $this->drawer($this->a)['especes']);

        // Un appareil vendu 130 000 en espèces.
        $this->sell(['imeis' => [$imeis[0]], 'payments' => [['method' => 'especes', 'amount' => 130000]]]);

        // Un appareil défectueux renvoyé : rien ne change au compte avant la réponse, puis avoir entier.
        $return = $this->sendBack([$imeis[1]]);
        $this->assertSame(DeviceStatus::RetourFournisseur, $this->statusOf($imeis[1]));
        $this->assertAccount($purchase->id, 100000, 0);
        app(AnswerSupplierReturnLine::class)->handle(
            $this->gerantA, $return->lines()->sole(), SupplierReturnOutcome::Avoir, ['idempotency_key' => (string) Str::uuid()],
        );
        $this->assertSame(SupplierReturnStatus::Clos, $return->fresh()->status);
        $this->assertAccount($purchase->id, 0, 0);
        $this->assertSame(PurchaseState::Paye, $purchase->fresh()->state());
        $this->assertSame(415000, $purchase->fresh()->total);
        $this->assertSame(315000, $purchase->fresh()->paid());

        // Caisse du jour : comptée sans écart par le vendeur, vérifiée par le gérant, clôturée par le vendeur.
        $expected = $float + 130000 - 150000;
        $this->assertSame($expected, array_sum($this->drawer($this->a)));
        $this->travelTo('2026-12-23 19:00:00');
        $this->actAs($this->vendeurA);
        $closing = app(CountCash::class)->handle($this->vendeurA, $this->a->id, ['especes' => $expected]);
        $this->assertSame($expected, array_sum($closing->expected));
        $this->assertSame([], array_filter($closing->differences));
        $this->actAs($this->gerantA);
        $closing = app(ReviewCashCount::class)->handle($this->gerantA, $closing, true);
        $this->actAs($this->vendeurA);
        $closing = app(CloseCash::class)->handle($this->vendeurA, $closing);
        $this->assertSame(CashClosingStatus::Cloturee, $closing->status);
        $this->assertSame([], array_filter($this->drawer($this->a)));
        $this->assertSame(['especes' => $expected], array_filter($this->safe($this->a)));
        $this->assertSame($expected, (int) CashMovement::withoutGlobalScopes()->sum('amount'));

        // Stock : 2 appareils en stock, 1 vendu, 1 rendu, et les 10 accessoires.
        $this->assertSame(
            [DeviceStatus::Vendu, DeviceStatus::Rendu, DeviceStatus::EnStock, DeviceStatus::EnStock],
            array_map($this->statusOf(...), $imeis),
        );
        $this->assertSame(10, Product::withoutGlobalScopes()->sole()->quantity);
        $this->assertQuantitiesMatchMovements();
        $this->assertAccountsHold();
    }

    public function test_demo_seeder_cree_factures_et_retours(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->assertSame(3, Supplier::count());
        $state = fn (string $number) => Purchase::withoutGlobalScopes()->where('invoice_number', $number)->sole()->state();
        $this->assertSame(
            [PurchaseState::Paye, PurchaseState::EnRetard, PurchaseState::Partiel],
            [$state('EA-01'), $state('F-087'), $state('KT-2041')],
        );
        $this->assertEqualsCanonicalizing(
            [SupplierReturnStatus::Clos, SupplierReturnStatus::Envoye],
            SupplierReturn::withoutGlobalScopes()->get()->pluck('status')->all(),
        );
        $this->assertQuantitiesMatchMovements();
        $this->assertAccountsHold();
    }

    /** Reste dû de la facture, avoir disponible et solde du compte. */
    private function assertAccount(int $purchaseId, int $due, int $credit): void
    {
        $this->assertSame($due, SupplierAccount::due($purchaseId));
        $this->assertSame($credit, SupplierAccount::credit($this->a->id, $this->grossiste->id));
        $this->assertSame($due - $credit, SupplierAccount::balance($this->grossiste->id, $this->a->id));
        $this->assertAccountsHold();
    }

    private function statusOf(string $imei): DeviceStatus
    {
        return Device::withoutGlobalScopes()->where('imei', $imei)->sole()->status;
    }
}
