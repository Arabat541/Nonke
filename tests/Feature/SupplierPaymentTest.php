<?php

namespace Tests\Feature;

use App\Actions\Cash\PaySupplier;
use App\Actions\Stock\CorrectDevice;
use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\RecordPurchase;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class SupplierPaymentTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->gerantA->givePermissionTo('stock.acheter');
    }

    private function purchase(): Purchase
    {
        $model = PhoneModel::factory()->create();
        $this->actingAs($this->gerantA);

        return app(RecordPurchase::class)->handle($this->gerantA, [
            'shop_id' => $this->a->id, 'supplier' => 'Grossiste Adjamé', 'invoice_number' => 'F-001',
            'purchased_on' => '2026-12-19', 'idempotency_key' => (string) Str::uuid(),
            'devices' => [
                ['phone_model_id' => $model->id, 'imei' => '490154203237518', 'condition' => 'occasion', 'acquisition_cost' => 200000],
                ['phone_model_id' => $model->id, 'imei' => '356938035643809', 'condition' => 'occasion', 'acquisition_cost' => 200000],
            ],
            'accessories' => [['accessory_id' => Accessory::factory()->create()->id, 'quantity' => 10, 'unit_cost' => 1500]],
        ]);
    }

    private function pay(Purchase $purchase, CashPlace $place, CashBucket $bucket, int $amount, ?string $reference = null, ?string $key = null, $actor = null): CashMovement
    {
        return app(PaySupplier::class)->handle($actor ?? $this->gerantA, $purchase, $place, $bucket, $amount, $reference, $key ?? (string) Str::uuid());
    }

    public function test_total_fige_a_l_enregistrement(): void
    {
        $purchase = $this->purchase();
        $this->assertSame(415000, $purchase->total);

        $device = Device::withoutGlobalScopes()->where('imei', '490154203237518')->firstOrFail();
        app(CorrectDevice::class)->handle($this->patron, $device, [
            'phone_model_id' => $device->phone_model_id, 'imei' => $device->imei, 'condition' => 'occasion', 'acquisition_cost' => 150000,
        ]);

        $this->assertSame(415000, $purchase->fresh()->total);
    }

    public function test_paiements_partiels_et_reste(): void
    {
        $purchase = $this->purchase();
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 300000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Orange, 200000);

        $first = $this->pay($purchase, CashPlace::Coffre, CashBucket::Especes, 300000);
        $this->assertSame(-300000, $first->amount);
        $this->assertSame(CashMovementType::Fournisseur, $first->type);
        $this->assertSame('Arrivage n° '.$purchase->id.' – Grossiste Adjamé – facture F-001', $first->reason);
        $this->assertSame(115000, $purchase->remaining());

        $this->pay($purchase, CashPlace::Tiroir, CashBucket::Orange, 115000, 'TX1');
        $this->assertSame(0, $purchase->remaining());
        $this->assertSame(415000, $purchase->paid());

        try {
            $this->pay($purchase, CashPlace::Tiroir, CashBucket::Orange, 1, 'TX2');
            $this->fail('Surpaiement accepté.');
        } catch (StockRuleViolation $e) {
            $this->assertStringContainsString('Reste à payer', $e->errors['amount']);
        }
        $this->assertSame(2, $purchase->cashMovements()->count());
    }

    public function test_vendeur_sans_stock_acheter_refuse(): void
    {
        $purchase = $this->purchase();
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);

        $this->assertFalse(PaySupplier::allowed($this->vendeurA, $purchase));
        $this->expectException(AuthorizationException::class);
        $this->pay($purchase, CashPlace::Tiroir, CashBucket::Especes, 1000, null, null, $this->vendeurA);
    }

    public function test_coffre_exige_caisse_coffre(): void
    {
        $purchase = $this->purchase();
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 500000);
        $user = User::factory()->vendeur($this->a)->create();
        $user->givePermissionTo('stock.acheter');

        $this->assertFalse(PaySupplier::allowed($user, $purchase, CashPlace::Coffre));
        $this->expectException(AuthorizationException::class);
        $this->pay($purchase, CashPlace::Coffre, CashBucket::Especes, 1000, null, null, $user);
    }

    public function test_paiement_fournisseur_double_envoi(): void
    {
        $purchase = $this->purchase();
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);
        $key = (string) Str::uuid();

        $one = $this->pay($purchase, CashPlace::Tiroir, CashBucket::Especes, 100000, null, $key);
        $two = $this->pay($purchase, CashPlace::Tiroir, CashBucket::Especes, 100000, null, $key);

        $this->assertSame($one->id, $two->id);
        $this->assertSame(1, $purchase->cashMovements()->count());
        $this->assertSame(400000, $this->drawer($this->a)['especes']);
    }

    public function test_paiement_permis_pendant_un_inventaire(): void
    {
        $purchase = $this->purchase();
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);
        app(OpenInventory::class)->handle($this->gerantA, $this->a->id);

        $this->pay($purchase, CashPlace::Tiroir, CashBucket::Especes, 50000);

        $this->assertSame(50000, $purchase->paid());
    }

    public function test_ecran_arrivage_paiement(): void
    {
        $purchase = $this->purchase();
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);

        $this->actingAs($this->gerantA)->get(route('arrivages.show', $purchase))->assertOk()->assertSee('Payer le fournisseur');
        $this->actingAs($this->vendeurA)->get(route('arrivages.show', $purchase))->assertOk()->assertDontSee('Paiement du fournisseur');

        $this->actingAs($this->gerantA)->post(route('arrivages.pay', $purchase), [
            'place' => 'tiroir', 'bucket' => 'especes', 'amount' => 100000, 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect(route('arrivages.show', $purchase));
        $this->assertSame(100000, $purchase->paid());

        $this->actingAs($this->vendeurA)->post(route('arrivages.pay', $purchase), [
            'place' => 'tiroir', 'bucket' => 'especes', 'amount' => 1000, 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
    }
}
