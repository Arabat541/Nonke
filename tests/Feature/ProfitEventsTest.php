<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\FinishRepair;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\AfterSales\StartRepair;
use App\Actions\Sales\CancelSale;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceCondition;
use App\Models\AfterSale;
use App\Models\Device;
use App\Support\Reports\ProfitEvents;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

class ProfitEventsTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-20 10:00:00');
        $this->setUpSales();
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 2000000);
    }

    /** @return array{0: int, 1: int, 2: int} ventes, bénéfice, téléphones */
    private function totals(?string $from = null, ?string $to = null, ?array $shops = null): array
    {
        $row = ProfitEvents::query($shops ?? [$this->a->id, $this->b->id], $from ? CarbonImmutable::parse($from) : null, $to ? CarbonImmutable::parse($to) : null)
            ->selectRaw(ProfitEvents::TOTALS)->first();

        return [(int) $row->revenue, (int) $row->profit, (int) $row->phones];
    }

    private function sav(Device $device): AfterSale
    {
        $this->actAs($this->vendeurA);

        return app(OpenAfterSale::class)->handle($this->vendeurA, $device, 'Panne', (string) Str::uuid());
    }

    public function test_vente_de_novembre_annulee_en_decembre_laisse_novembre_inchange(): void
    {
        $device = $this->deviceIn($this->a);
        $product = $this->productIn($this->a);
        $sale = $this->sell(['imeis' => [$device->imei], 'accessories' => [['accessory_id' => $product->accessory_id, 'product_id' => $product->id, 'quantity' => 2]],
            'discount' => 6000, 'payments' => $this->cash(250000)]);
        $this->assertSame([250000, 250000 - 200000 - 3000, 1], $this->totals('2026-11-01', '2026-11-30'));

        $this->travelTo('2026-12-02 09:00:00');
        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $sale, 'Erreur');

        $this->assertSame([250000, 47000, 1], $this->totals('2026-11-01', '2026-11-30'));
        $this->assertSame([-250000, -47000, -1], $this->totals('2026-12-01', '2026-12-31'));
        $this->assertSame([0, 0, 0], $this->totals());
        $this->assertSame([0, 0, 0], $this->totals(shops: [$this->b->id]));
    }

    public function test_echange_sur_echange_puis_remboursement_ne_laisse_que_la_reparation(): void
    {
        $first = $this->deviceIn($this->a, ['condition' => DeviceCondition::Neuf]);
        $second = $this->deviceIn($this->a, ['sale_price' => 270000, 'acquisition_cost' => 210000]);
        $third = $this->deviceIn($this->a, ['sale_price' => 300000, 'acquisition_cost' => 240000]);
        $this->sell(['imeis' => [$first->imei], 'warranty_days' => 90, 'discount' => 5000, 'payments' => $this->cash(245000)]);

        $this->actAs($this->gerantA);
        app(ExchangeDevice::class)->handle($this->gerantA, $this->sav($first), $second->imei, $this->cash(20000), 'k1');
        $this->assertSame([265000, 55000, 1], $this->totals());

        $repair = $this->sav($second->fresh());
        app(StartRepair::class)->handle($this->gerantA, $repair, null);
        app(FinishRepair::class)->handle($this->gerantA, $repair, 7000, CashPlace::Tiroir, CashBucket::Especes, null);
        $this->assertSame([265000, 48000, 1], $this->totals());

        app(ExchangeDevice::class)->handle($this->gerantA, $this->sav($second->fresh()), $third->imei, $this->cash(30000), 'k2');
        $this->assertSame([295000, 295000 - 240000 - 7000, 1], $this->totals());

        $refund = app(RefundAfterSale::class)->handle($this->gerantA, $this->sav($third->fresh()), CashPlace::Tiroir, CashBucket::Especes, null);
        $this->assertSame(295000, $refund->refund_amount);
        $this->assertSame([0, -7000, 0], $this->totals());

        // L'état copié à la vente reste « neuf », la fiche est devenue « occasion ».
        $this->assertSame('occasion', $first->fresh()->condition->value);
        $this->assertSame([245000, 45000, 1], $this->sumOf('vente'));
        $this->assertSame(1, ProfitEvents::query([$this->a->id])->where('e.kind', 'vente')->where('e.condition', 'neuf')->count());
        $this->assertSame(1, ProfitEvents::query([$this->a->id])->where('e.kind', 'retour')->where('e.condition', 'neuf')->count());
    }

    private function sumOf(string $kind): array
    {
        $row = ProfitEvents::query([$this->a->id])->where('e.kind', $kind)->selectRaw(ProfitEvents::TOTALS)->first();

        return [(int) $row->revenue, (int) $row->profit, (int) $row->phones];
    }

    public function test_credit_compte_a_la_remise_et_troc_au_prix_entier(): void
    {
        $this->identify($this->a);
        $plan = $this->prepareCredit($this->creditDevice($this->a));
        $this->assertSame([0, 0, 0], $this->totals());
        $this->signCredit($plan);
        $this->assertSame([150000, 50000, 1], $this->totals());

        $this->trade($this->creditDevice($this->a));
        $this->assertSame([300000, 100000, 2], $this->totals());
        $this->assertSame([0, 0, 0], $this->totals('2026-11-21'));
    }
}
