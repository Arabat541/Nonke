<?php

namespace Tests\Feature;

use App\Actions\Sales\CollectSale;
use App\Actions\Sales\ReviewDiscount;
use App\Actions\Stock\FinishDeviceRepair;
use App\Actions\Stock\SetDevicePrice;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\DeviceRepair;
use App\Models\Sale;
use App\Models\TradeIn;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTradeIns;
use Tests\TestCase;

/** Fin d'étape 7 : un troc du premier contrôle à la revente de l'ancien téléphone, juste au franc. */
class TradeInScenarioTest extends TestCase
{
    use BuildsTradeIns, RefreshDatabase;

    private const OLD = '356938035643809';

    public function test_un_troc_complet_tombe_juste(): void
    {
        $this->setUpSales();
        $this->deductions(['fissures' => ['leger' => 10000], 'chargeur' => ['grave' => 5000]]);
        $phone = $this->deviceIn($this->a, ['sale_price' => 150000, 'acquisition_cost' => 110000]);

        // 100 000 − 10 000 − 5 000 = 85 000 suggérés, plafond 89 250 : 95 000 attend la validation, sans argent ni reprise.
        $sale = $this->trade($phone, [
            'answers' => $this->answers(['fissures' => 'leger', 'chargeur' => 'grave']), 'suggested_price' => 85000, 'final_price' => 95000,
        ], ['payments' => []]);
        $this->assertSame(SaleStatus::EnAttente, $sale->status);
        $this->assertSame(DeviceStatus::Reserve, $phone->fresh()->status);
        $this->assertNull($this->deviceByImei(self::OLD));
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->count());

        $this->actAs($this->gerantA);
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, true);
        $this->assertSame(SaleStatus::AEncaisser, $sale->fresh()->status);

        // Complément de 55 000 F, en deux moyens.
        $this->actAs($this->vendeurA);
        app(CollectSale::class)->handle($this->vendeurA, $sale->fresh(), [
            ['method' => 'especes', 'amount' => 35000],
            ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'W-55', 'amount' => 20000],
        ]);
        $this->assertSame(SaleStatus::Payee, $sale->fresh()->status);
        $this->assertSame(DeviceStatus::Vendu, $phone->fresh()->status);

        $old = $this->deviceByImei(self::OLD);
        $this->assertSame(
            [DeviceStatus::AReparer, DeviceOrigin::Troc, 95000, null],
            [$old->status, $old->origin, $old->costPrice(), $old->sale_price],
        );

        // Réparation de 12 000 F depuis le tiroir, prix fixé par le gérant, revente à 130 000 F.
        $this->actAs($this->patron);
        app(FinishDeviceRepair::class)->handle($this->patron, $old, 12000, CashPlace::Tiroir, CashBucket::Especes, null, null, (string) Str::uuid());
        $this->actAs($this->gerantA);
        app(SetDevicePrice::class)->handle($this->gerantA, $old->fresh(), 130000, false);
        $this->assertSame([DeviceStatus::PretAVendre, 107000], [$old->fresh()->status, $old->fresh()->costPrice()]);

        $resale = $this->sell(['imeis' => [self::OLD], 'payments' => [['method' => 'especes', 'amount' => 130000]]]);
        $this->assertSame(DeviceStatus::Vendu, $old->fresh()->status);

        // Caisse : 35 000 − 12 000 + 130 000 en espèces, 20 000 par Wave.
        $drawer = $this->drawer($this->a);
        $this->assertSame([153000, 20000, 173000], [$drawer['especes'], $drawer['wave'], array_sum($drawer)]);
        $this->assertSame(0, array_sum($this->safe($this->a)));

        // Bénéfices : 150 000 − 110 000, puis 130 000 − (95 000 + 12 000). Leur somme = argent reçu − téléphone acheté 110 000.
        $profit = fn (Sale $s) => $s->items()->get()->sum(fn ($i) => $i->line_total - $i->unit_cost * $i->quantity);
        $this->assertSame([40000, 23000], [$profit($sale), $profit($resale)]);
        $this->assertSame($profit($sale) + $profit($resale), array_sum($drawer) - 110000);
        $this->assertPaymentsMatchCash();
    }

    public function test_demo_seeder_cree_des_trocs(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->assertSame(
            [SaleStatus::Payee, SaleStatus::Payee, SaleStatus::EnAttente],
            TradeIn::withoutGlobalScopes()->orderBy('id')->get()->map(fn ($t) => Sale::withoutGlobalScopes()->find($t->sale_id)->status)->all(),
        );
        $this->assertSame(
            [DeviceStatus::AReparer, DeviceStatus::PretAVendre],
            Device::withoutGlobalScopes()->where('origin', DeviceOrigin::Troc)->orderBy('id')->get()->pluck('status')->all(),
        );
        $this->assertSame(5000, DeviceRepair::withoutGlobalScopes()->sole()->cost);
        $this->assertPaymentsMatchCash();
    }
}
