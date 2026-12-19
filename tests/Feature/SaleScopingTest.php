<?php

namespace Tests\Feature;

use App\Actions\Stock\CorrectDevice;
use App\Actions\Stock\SendTransfer;
use App\Enums\DeviceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Support\ShopContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class SaleScopingTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shopA;

    private Shop $shopB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->shopA = Shop::factory()->create();
        $this->shopB = Shop::factory()->create();
    }

    private function paymentFor(Sale $sale): Payment
    {
        return Payment::create([
            'shop_id' => $sale->shop_id,
            'sale_id' => $sale->id,
            'kind' => PaymentKind::Encaissement,
            'method' => PaymentMethod::Especes,
            'amount' => 1000,
            'user_id' => $sale->seller_id,
        ]);
    }

    public function test_un_vendeur_de_a_ne_lit_ni_les_ventes_ni_les_paiements_de_b(): void
    {
        $saleA = Sale::factory()->for($this->shopA)->create();
        $saleB = Sale::factory()->for($this->shopB)->create();
        $this->paymentFor($saleA);
        $this->paymentFor($saleB);

        $this->actingAs(User::factory()->vendeur($this->shopA)->create());
        app()->forgetScopedInstances();

        $this->assertNull(Sale::find($saleB->id));
        $this->assertNotNull(Sale::find($saleA->id));
        $this->assertSame(1, Sale::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame($saleA->id, Payment::first()->sale_id);

        $this->actingAs(User::factory()->patron()->create());
        app()->forgetScopedInstances();
        app(ShopContext::class)->select(null);

        $this->assertSame(2, Sale::count());
        $this->assertSame(2, Payment::count());
    }

    public function test_un_paiement_ne_se_modifie_ni_ne_se_supprime(): void
    {
        $payment = $this->paymentFor(Sale::factory()->for($this->shopA)->create());

        try {
            $payment->update(['amount' => 5]);
            $this->fail('La modification aurait dû être refusée.');
        } catch (LogicException) {
            $this->assertSame(1000, $payment->fresh()->amount);
        }

        $this->expectException(LogicException::class);
        $payment->delete();
    }

    public function test_un_appareil_reserve_n_est_pas_vendable_ni_transferable(): void
    {
        $gerant = User::factory()->gerant($this->shopA)->create();
        $device = Device::factory()->for($this->shopA)->create(['status' => DeviceStatus::Reserve, 'sale_price' => 100000]);

        $this->assertFalse($device->isSellable());

        $this->actingAs($gerant);
        app()->forgetScopedInstances();

        try {
            app(SendTransfer::class)->handle($gerant, [
                'from_shop_id' => $this->shopA->id,
                'to_shop_id' => $this->shopB->id,
                'idempotency_key' => (string) Str::uuid(),
                'imeis' => [$device->imei],
            ]);
            $this->fail('Le transfert aurait dû être refusé.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('imeis.0', $e->errors);
        }
        $this->assertSame(DeviceStatus::Reserve, $device->fresh()->status);
    }

    public function test_correction_refusee_pour_un_appareil_reserve(): void
    {
        $patron = User::factory()->patron()->create();
        $device = Device::factory()->for($this->shopA)->create(['status' => DeviceStatus::Reserve]);

        $this->assertFalse(CorrectDevice::allowed($patron, $device));

        $this->expectException(AuthorizationException::class);
        app(CorrectDevice::class)->handle($patron, $device, [
            'phone_model_id' => $device->phone_model_id, 'imei' => $device->imei,
            'condition' => $device->condition->value, 'acquisition_cost' => 1,
        ]);
    }
}
