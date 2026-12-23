<?php

namespace Tests\Feature;

use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\CancelSale;
use App\Actions\Stock\FinishDeviceRepair;
use App\Actions\Stock\MarkDeviceFound;
use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\SendTransfer;
use App\Actions\Stock\SettleTransfer;
use App\Actions\Stock\ValidateInventory;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Enums\DeviceStatus;
use App\Models\CreditPlan;
use App\Models\Device;
use App\Models\Purchase;
use App\Support\Reports\Timeline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

class TimelineTest extends TestCase
{
    use BuildsCredits, BuildsSuppliers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-02 10:00:00');
        $this->setUpSales();
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 1000000);
    }

    private function bought(int $cost = 100000): Device
    {
        $purchase = $this->purchaseOf($this->supplier(), $cost);
        $device = Device::withoutGlobalScopes()->where('purchase_id', $purchase->id)->sole();
        $device->update(['sale_price' => 150000]);

        return $device;
    }

    /** @return array{0: int, 1: int} appareils et valeur à une date */
    private function stock(string $on, ?array $shops = null): array
    {
        $moves = Timeline::devices($shops ?? [$this->a->id]);

        return [Timeline::at($moves, CarbonImmutable::parse($on), 'units'), Timeline::at($moves, CarbonImmutable::parse($on))];
    }

    /** Le stock reconstitué aujourd'hui est celui des fiches. */
    private function assertStockMatches(): void
    {
        foreach ([$this->a, $this->b] as $shop) {
            $devices = Device::withoutGlobalScopes()->where('shop_id', $shop->id)->whereIn('status', [DeviceStatus::EnStock, DeviceStatus::PretAVendre, DeviceStatus::AReparer])->get();
            $this->assertSame([$devices->count(), (int) $devices->sum(fn ($d) => $d->costPrice())], $this->stock(now()->toDateString(), [$shop->id]));
            // Lire depuis une date récente donne le même passé que tout relire.
            foreach (range(1, 12) as $ago) {
                $from = CarbonImmutable::today()->subDays($ago);
                [$short, $full] = [Timeline::devices([$shop->id], $from), Timeline::devices([$shop->id])];
                foreach ([$from->subDay(), $from, CarbonImmutable::today()] as $day) {
                    foreach (['units', 'value'] as $column) {
                        $this->assertSame(Timeline::at($full, $day, $column), Timeline::at($short, $day, $column));
                    }
                }
            }
        }
    }

    public function test_achat_reserve_abandon_vente_annulation(): void
    {
        $device = $this->bought();
        $this->assertSame([0, 0], $this->stock('2026-11-01'));
        $this->assertSame([1, 100000], $this->stock('2026-11-02'));

        $this->travelTo('2026-11-05 10:00:00');
        $sale = $this->sell(['imeis' => [$device->imei], 'discount' => 50000]);
        $this->assertSame([0, 0], $this->stock('2026-11-05'));
        $this->actAs($this->gerantA);
        app(AbandonSale::class)->handle($this->gerantA, $sale);
        $this->assertSame([1, 100000], $this->stock('2026-11-05'));

        $this->travelTo('2026-11-10 10:00:00');
        $sold = $this->sell(['imeis' => [$device->imei], 'payments' => $this->cash(150000)]);
        $this->assertStockMatches();
        $this->travelTo('2026-11-15 10:00:00');
        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $sold, 'Erreur');

        $this->assertSame([[1, 100000], [0, 0], [1, 100000]], [$this->stock('2026-11-09'), $this->stock('2026-11-12'), $this->stock('2026-11-15')]);
        $this->assertStockMatches();
    }

    public function test_transfert_perdu_puis_retrouve_et_reparation(): void
    {
        [$kept, $lost] = [$this->bought(100000), $this->bought(80000)];
        $this->actAs($this->gerantA);
        $transfer = app(SendTransfer::class)->handle($this->gerantA, ['from_shop_id' => $this->a->id, 'to_shop_id' => $this->b->id,
            'idempotency_key' => (string) Str::uuid(), 'note' => null, 'imeis' => [$kept->imei, $lost->imei], 'accessories' => []]);
        $this->assertSame([0, 0], $this->stock('2026-11-02'));

        $this->travelTo('2026-11-03 10:00:00');
        $item = $transfer->items()->where('item_id', $lost->id)->sole();
        $this->actAs($this->gerantB);
        app(ReceiveTransfer::class)->handle($this->gerantB, $transfer, ['missing_item_ids' => [$item->id]]);
        $this->actAs($this->patron);
        app(SettleTransfer::class)->handle($this->patron, $transfer->fresh(), [$item->id => 'perdu'], 'Introuvable');
        $this->assertSame([1, 100000], $this->stock('2026-11-03', [$this->b->id]));
        $this->assertStockMatches();

        $this->travelTo('2026-11-04 10:00:00');
        app(MarkDeviceFound::class)->handle($this->patron, $lost->fresh(), 'Retrouvé');
        $this->assertSame([1, 80000], $this->stock('2026-11-04'));
        $this->assertStockMatches();

        // Un troc entre « à réparer » : la réparation compte dès l'entrée, et la sortie remet tout à 0.
        $this->travelTo('2026-11-06 10:00:00');
        $this->trade($this->creditDevice($this->a));
        $traded = $this->deviceByImei('356938035643809');
        $this->travelTo('2026-11-08 10:00:00');
        $this->actAs($this->patron);
        app(FinishDeviceRepair::class)->handle($this->patron, $traded, 15000, CashPlace::Tiroir, CashBucket::Especes, null, null, (string) Str::uuid());
        $traded->fresh()->update(['sale_price' => 130000]);
        $this->travelTo('2026-11-09 10:00:00');
        $this->sell(['imeis' => [$traded->imei], 'payments' => $this->cash(130000)]);
        $moves = Timeline::devices([$this->a->id])->whereIn('type', ['troc', 'vente']);
        $this->assertSame(115000, (int) $moves->where('type', 'troc')->sum('value'));

        // Le coût corrigé après la vente ne change pas la valeur du séjour : elle retombe toujours sur 0.
        $traded->fresh()->update(['acquisition_cost' => 1]);
        $moves = Timeline::devices([$this->a->id])->whereIn('type', ['troc']);
        $this->assertSame(115000, (int) $moves->sum('value'));
    }

    public function test_perdu_a_l_inventaire_sort_du_stock(): void
    {
        $this->bought(90000);
        $this->travelTo('2026-11-07 10:00:00');
        $this->actAs($this->gerantA);
        $inventory = app(OpenInventory::class)->handle($this->gerantA, $this->a->id);
        app(ValidateInventory::class)->handle($this->gerantA, $inventory, []);
        $this->assertSame([[1, 90000], [0, 0]], [$this->stock('2026-11-06'), $this->stock('2026-11-07')]);
        $this->assertStockMatches();
    }

    public function test_dettes_des_clients_et_des_fournisseurs(): void
    {
        $plan = $this->credit($this->a);
        $debt = fn (string $on) => Timeline::at(Timeline::customerDebt([$this->a->id]), CarbonImmutable::parse($on));
        $this->travelTo('2026-12-08 10:00:00'); // première échéance le 2 décembre : pénalité de 300
        $this->payCredit($plan, 10300);
        $this->assertSame([0, 90000, 80000], [$debt('2026-11-01'), $debt('2026-12-07'), $debt('2026-12-08')]);
        $this->assertSame($plan->fresh()->balance(), $debt('2026-12-08'));
        $this->assertSame(300, (int) Timeline::penalties([$this->a->id])->sum('value'));

        $this->travelTo('2026-12-10 10:00:00');
        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $plan->sale, 'Accord');
        $this->assertSame(CreditState::Annule, $plan->fresh()->state);
        $this->assertSame([80000, 0], [$debt('2026-12-09'), $debt('2026-12-10')]);
        $this->assertSame(0, (int) Timeline::penalties([$this->a->id])->sum('value'));

        $this->bought(70000);
        $purchase = Purchase::withoutGlobalScopes()->latest('id')->first();
        $this->travelTo('2026-12-12 10:00:00');
        $this->payOutside($purchase, 30000);
        $owed = Timeline::supplierDebt([$this->a->id]);
        $this->assertSame([70000, 40000], [Timeline::at($owed, CarbonImmutable::parse('2026-12-11')), Timeline::at($owed, CarbonImmutable::parse('2026-12-12'))]);
        $this->assertSame(0, (int) Timeline::supplierDebt([$this->b->id])->sum('value'));
        $this->assertCount(1, CreditPlan::withoutGlobalScopes()->get());
    }
}
