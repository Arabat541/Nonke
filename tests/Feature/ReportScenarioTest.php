<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\Cash\CloseCash;
use App\Actions\Cash\CollectSafe;
use App\Actions\Cash\CountCash;
use App\Actions\Cash\RecordExpense;
use App\Actions\Cash\ReviewCashCount;
use App\Actions\Sales\CancelSale;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Models\CashMovement;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Shop;
use App\Models\SupplierLedgerEntry;
use App\Support\Cash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\Feature\Concerns\ReadsReports;
use Tests\TestCase;

/** Fin d'étape 9 : deux boutiques, deux mois ; chaque chiffre recoupe la caisse, le stock et les comptes, au franc. */
class ReportScenarioTest extends TestCase
{
    use BuildsCredits, BuildsSuppliers, ReadsReports, RefreshDatabase;

    protected function identify(Shop $shop, ?Customer $customer = null): CustomerIdentity
    {
        $this->actAs($this->patron);
        $this->customer->update(['address' => 'Quartier Commerce']);

        return CustomerIdentity::create(['shop_id' => $shop->id, 'customer_id' => $this->customer->id, 'type' => 'cni', 'number' => 'CI-1', 'issued_on' => '2022-01-10',
            'expires_on' => '2032-01-09', 'photo_path' => 'x.jpg', 'user_id' => $this->patron->id]);
    }

    /** Appareil acheté à crédit au fournisseur, avec un prix de vente. */
    private function buy(Shop $shop, int $cost, int $price): Device
    {
        $purchase = $this->purchaseOf($this->grossiste, $cost, ['shop_id' => $shop->id, 'devices' => [[
            'phone_model_id' => $this->model, 'imei' => (string) ++$this->imeiSerial, 'condition' => 'occasion', 'acquisition_cost' => $cost, 'sale_price' => $price,
        ]]]);

        return Device::withoutGlobalScopes()->where('purchase_id', $purchase->id)->sole();
    }

    private $grossiste;

    private int $model;

    public function test_deux_boutiques_sur_deux_mois_tombent_juste(): void
    {
        $this->travelTo('2026-11-03 09:00:00');
        $this->setUpSales();
        $this->grossiste = $this->supplier();
        $this->model = PhoneModel::factory()->create()->id;

        // Novembre. A : deux ventes au comptant et un crédit ; B : une vente et un troc.
        $a = array_map(fn ($i) => $this->buy($this->a, 100000 + $i * 10000, 150000 + $i * 10000), range(0, 4));
        $b = array_map(fn () => $this->buy($this->b, 80000, 130000), range(0, 2));
        $cancelled = $this->sell(['imeis' => [$a[0]->imei], 'payments' => $this->cash(150000)]);
        $this->sell(['imeis' => [$a[1]->imei], 'warranty_days' => 90, 'discount' => 5000, 'payments' => $this->cash(155000)]);
        $this->sell(['imeis' => [$b[0]->imei], 'payments' => $this->cash(130000)], $this->vendeurB);
        $this->trade($b[1], ['final_price' => 100000], [], $this->vendeurB);
        $this->identify($this->a);
        $plan = $this->signCredit($this->prepareCredit($a[2], ['deposit' => 70000, 'installment_amount' => 34000]));
        $this->actAs($this->patron);
        app(RecordExpense::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 25000, 'Loyer', null, 'd1');
        $this->payOutside($b[0]->purchase()->withoutGlobalScopes()->sole(), 80000);

        // Caisse de A comptée avec 1 000 F en moins, clôturée puis collectée.
        $this->actAs($this->vendeurA);
        $closing = app(CountCash::class)->handle($this->vendeurA, $this->a->id, ['especes' => 150000 + 155000 + 70000 - 25000 - 1000], 'Manque');
        $this->actAs($this->gerantA);
        app(ReviewCashCount::class)->handle($this->gerantA, $closing, true);
        $this->actAs($this->vendeurA);
        app(CloseCash::class)->handle($this->vendeurA, $closing->fresh());
        $this->actAs($this->patron);
        app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 200000] + Cash::balances($this->a->id, CashPlace::Coffre), 'Reste', 'c1');

        $november = ['du' => '2026-11-01', 'au' => '2026-11-30'];
        $before = $this->report('benefice', input: $november)['Total de la période']->total;
        // A : 50 000 + 45 000 + 50 000 ; B : 50 000 + 50 000.
        $this->assertSame([735000, 245000], [$before['revenue'], $before['profit']]);

        // Décembre : échéance payée, vente de novembre annulée, échange avec complément, une vente dans B.
        $this->travelTo('2026-12-09 09:00:00');
        $this->payCredit($plan, 30000);
        $this->sell(['imeis' => [$b[2]->imei], 'payments' => $this->cash(130000)], $this->vendeurB);
        $this->actAs($this->patron);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 200000);
        app(CancelSale::class)->handle($this->patron, $cancelled, 'Erreur');
        $this->actAs($this->vendeurA);
        $sav = app(OpenAfterSale::class)->handle($this->vendeurA, $a[1]->fresh(), 'Panne', (string) Str::uuid());
        $this->actAs($this->gerantA);
        app(ExchangeDevice::class)->handle($this->gerantA, $sav, $a[4]->imei, $this->cash(30000), 'e1');

        // Novembre n'a pas bougé.
        $this->assertSame($before, $this->report('benefice', input: $november)['Total de la période']->total);
        // Décembre : −50 000 (annulation), −45 000 + (185 000 − 140 000) (échange), +50 000 (vente B).
        $december = $this->report('benefice')['Total de la période']->total;
        $this->assertSame([10000, 0], [$december['revenue'], $december['profit']]);
        $trend = $this->report('evolution');
        $months = $this->rows($trend['Bénéfice et dépenses']);
        $this->assertSame([245000, 0], array_column(array_slice($months, -2), 'profit'));
        $this->assertSame([245000 - 25000 - 1000 + $this->collectGap(), end($months)['penalties']], array_column(array_slice($months, -2), 'result'));
        $this->assertGreaterThan(0, end($months)['penalties']);
        $this->assertSame($before['profit'] + $december['profit'], $this->report('boutiques', input: ['du' => '2026-11-01', 'au' => '2026-12-31'])['Boutiques']->total['profit']);

        // Chaque jour de caisse finit comme le suivant commence, et le dernier est le solde des registres, par boutique et au total.
        foreach ([[$this->a->id], [$this->b->id], [$this->a->id, $this->b->id]] as $shops) {
            $first = $this->report('caisse', input: ['date' => '2026-11-03', 'boutiques' => $shops])['Soldes']->total;
            $last = $this->report('caisse', input: ['date' => '2026-12-09', 'boutiques' => $shops])['Soldes']->total;
            $this->assertSame([0, $first['closing']], [$first['opening'], $last['opening']]);
            $this->assertSame((int) CashMovement::withoutGlobalScopes()->whereIn('shop_id', $shops)->sum('amount'), $last['closing']);
        }
        $income = $this->rows($trend['Argent encaissé auprès des clients']);
        $this->assertSame((int) CashMovement::withoutGlobalScopes()->whereIn('type', ['vente', 'acompte', 'echeance', 'complement_sav', 'remboursement'])->sum('amount'), array_sum(array_column($income, 'income')));

        // Stock, dettes des clients et des fournisseurs : l'Évolution finit sur les situations d'aujourd'hui.
        $stock = $this->rows($trend['Stock en fin de période']);
        $present = Device::withoutGlobalScopes()->whereIn('status', [DeviceStatus::EnStock, DeviceStatus::PretAVendre, DeviceStatus::AReparer])->get();
        $this->assertSame([$present->count(), (int) $present->sum(fn ($d) => $d->costPrice())], [end($stock)['stockDevices'], end($stock)['stockValue']]);
        $this->assertSame($present->count(), $this->report('stock')['Appareils par statut']->total['count']);
        $debts = $this->rows($trend['Dettes en fin de période']);
        $clients = $this->report('trocs-dettes')['Dettes des clients']->total;
        $this->assertSame([$clients['balance'], $clients['owed']], [end($debts)['customerDebt'], CreditPlan::withoutGlobalScopes()->sole()->owed()]);
        $owed = (int) SupplierLedgerEntry::withoutGlobalScopes()->sum('amount');
        $this->assertSame([$owed, $owed], [end($debts)['supplierDebt'], $this->report('dettes-fournisseurs')['Comptes fournisseurs']->total['balance']]);
        $this->assertCreditsHold();
        $this->assertAccountsHold();
    }

    private function collectGap(): int
    {
        return (int) CashMovement::withoutGlobalScopes()->where('type', 'ecart_collecte')->sum('amount');
    }
}
