<?php

namespace Tests\Feature;

use App\Actions\Cash\CloseCash;
use App\Actions\Cash\CollectSafe;
use App\Actions\Cash\CountCash;
use App\Actions\Cash\MoveSafeToDrawer;
use App\Actions\Cash\RecordExpense;
use App\Actions\Cash\ReviewCashCount;
use App\Actions\Sales\CancelSale;
use App\Actions\Suppliers\AnswerSupplierReturnLine;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\SupplierReturnOutcome;
use App\Models\CashMovement;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Models\Device;
use App\Models\Product;
use App\Models\Shop;
use App\Models\SupplierLedgerEntry;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRegistry;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\Feature\Concerns\BuildsSupplierReturns;
use Tests\Feature\Concerns\ReadsReports;
use Tests\TestCase;

/** Chaque chiffre d'un rapport recoupe la caisse, le stock, les crédits ou le grand livre. */
class ReportsTest extends TestCase
{
    use BuildsCredits, BuildsSupplierReturns, ReadsReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:00:00');
        $this->setUpSupplierReturns();
    }

    /** Une fiche créée par un vendeur irait toujours dans sa boutique : le patron la crée. */
    protected function deviceIn(Shop $shop, array $attributes = []): Device
    {
        $this->actAs($this->patron);

        return Device::factory()->for($shop)->create($attributes + ['status' => DeviceStatus::EnStock, 'acquisition_cost' => 200000, 'repair_cost' => 0, 'sale_price' => 250000]);
    }

    protected function identify(Shop $shop, ?Customer $customer = null): CustomerIdentity
    {
        $this->actAs($this->patron);
        $customer ??= $this->customer;
        $customer->update(['address' => 'Quartier Commerce']);

        return CustomerIdentity::create(['shop_id' => $shop->id, 'customer_id' => $customer->id, 'type' => 'cni', 'number' => 'CI-0001', 'issued_on' => '2022-01-10',
            'expires_on' => '2032-01-09', 'photo_path' => 'x.jpg', 'user_id' => $this->patron->id]);
    }

    private function closeDay(Shop $shop, array $counted, ?string $note = null): void
    {
        [$seller, $manager] = $shop->is($this->a) ? [$this->vendeurA, $this->gerantA] : [$this->vendeurB, $this->gerantB];
        $this->actAs($seller);
        $closing = app(CountCash::class)->handle($seller, $shop->id, $counted, $note);
        $this->actAs($manager);
        $closing = app(ReviewCashCount::class)->handle($manager, $closing, true);
        $this->actAs($seller);
        app(CloseCash::class)->handle($seller, $closing);
    }

    public function test_caisse_du_jour_recoupe_le_registre_et_la_cloture(): void
    {
        $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        $this->travelTo('2026-12-11 09:00:00');
        $wave = [['method' => 'especes', 'amount' => 50000], ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'W1', 'amount' => 200000]];
        $sale = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $wave]);
        $this->sell(['imeis' => [$this->deviceIn($this->b)->imei], 'payments' => $this->cash(250000)], $this->vendeurB);
        $this->actAs($this->patron);
        app(RecordExpense::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 20000, 'Eau', null, 'd1');
        $this->closeDay($this->a, ['especes' => 279000, 'wave' => 200000], 'Il manque 1 000');
        $this->actAs($this->patron);
        app(MoveSafeToDrawer::class)->handle($this->patron, $this->a->id, CashBucket::Especes, 60000, 'Monnaie', null, 'm1');
        app(CancelSale::class)->handle($this->patron, $sale, 'Erreur', CashPlace::Coffre);
        app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 169000], null, 'c1');
        $this->travelTo('2026-12-12 09:00:00');
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 777);

        $sections = $this->report('caisse', input: ['date' => '2026-12-11']);
        $balances = $sections['Soldes'];
        foreach ($this->rows($balances) as $row) {
            $this->assertSame($row['closing'], $row['opening'] + $row['in'] - $row['out'] + $row['moved'] + $row['gap']);
        }
        $registry = fn (?int $shop = null) => (int) CashMovement::withoutGlobalScopes()->when($shop, fn ($q) => $q->where('shop_id', $shop))
            ->where('created_at', '<', '2026-12-12')->sum('amount');
        $this->assertSame($registry(), $balances->total['closing']);
        $this->assertSame([250000, 0, -1000], [$balances->total['opening'], $balances->total['moved'], $balances->total['gap']]);
        $this->assertSame($registry($this->a->id), $this->report('caisse', input: ['date' => '2026-12-11', 'boutiques' => [$this->a->id]])['Soldes']->total['closing']);

        // Entrées : deux ventes ; sorties : dépense, remboursement et collecte.
        $flows = $sections['Entrées et sorties'];
        $this->assertSame([$flows->total['in'], $flows->total['out']], [$balances->total['in'], $balances->total['out']]);
        $this->assertSame(500000, $flows->total['in']);
        $this->assertSame(-1000, $this->rows($sections['Clôtures terminées ce jour'])[0]['gap']);
        $this->assertSame((int) CashMovement::withoutGlobalScopes()->whereDate('created_at', '2026-12-11')->sum('amount'),
            array_sum(array_column($this->rows($sections['Détail des lignes']), 'amount')));

        $mine = $this->report('caisse', input: ['date' => '2026-12-11', 'utilisateur' => $this->vendeurB->id]);
        $this->assertArrayNotHasKey('Soldes', $mine);
        $this->assertCount(1, $this->rows($mine['Détail des lignes']));
        $this->assertSame([], $this->rows($this->report('caisse', input: ['date' => '2026-12-09'])['Soldes']));
    }

    public function test_benefice_filtre_par_etat_vendeur_et_fournisseur(): void
    {
        $bought = $this->boughtDevice(['sale_price' => 150000], cost: 100000);
        $new = $this->deviceIn($this->a, ['condition' => DeviceCondition::Neuf]);
        $cable = $this->productIn($this->a);
        $this->sell(['imeis' => [$bought->imei], 'payments' => $this->cash(150000)]);
        $this->sell(['imeis' => [$new->imei], 'accessories' => [['product_id' => $cable->id, 'quantity' => 2]], 'payments' => $this->cash(256000)], $this->gerantA);
        $plan = $this->credit($this->b);

        $all = $this->report('benefice');
        $this->assertSame(['label' => 'Total', 'units' => 5, 'revenue' => 556000, 'cost' => 403000, 'profit' => 153000], $all['Total de la période']->total);
        $rows = collect($this->rows($all['Détail par téléphone']))->keyBy('imei');
        $this->assertSame([50000, 'Grossiste Adjamé', null], [$rows[$bought->imei]['profit'], $rows[$bought->imei]['supplier'], $rows[$bought->imei]['due']]);
        $this->assertSame($plan->owed(), $rows[$plan->device->imei]['due']);

        $profit = fn (array $input) => $this->report('benefice', input: $input)['Total de la période']->total['profit'];
        $this->assertSame(50000, $profit(['etat' => 'neuf']));
        $this->assertSame(50000, $profit(['fournisseur' => $this->grossiste->id]));
        $this->assertSame(53000, $profit(['vendeur' => $this->gerantA->id]));
        $this->assertSame(100000, $profit(['fournisseur' => 'troc']));
        $this->assertSame(153000, $profit(['fournisseur' => 'inconnu']));
        $this->assertSame(0, $profit(['du' => '2026-12-11', 'au' => '2026-12-31']));
    }

    public function test_stock_recoupe_les_fiches_et_cache_les_couts(): void
    {
        $old = $this->boughtDevice(cost: 90000);
        $this->travelTo('2026-12-20 09:00:00');
        $this->deviceIn($this->a, ['status' => DeviceStatus::AReparer, 'acquisition_cost' => 50000]);
        $this->deviceIn($this->a, ['status' => DeviceStatus::Vendu]);
        $this->deviceIn($this->b);
        $this->productIn($this->a)->update(['alert_threshold' => 10]);
        $this->productIn($this->b)->update(['alert_threshold' => 9]);

        $stock = $this->report('stock');
        $devices = Device::withoutGlobalScopes()->where('status', '!=', DeviceStatus::Vendu)->get();
        $this->assertSame([$devices->count(), (int) $devices->sum(fn ($d) => $d->costPrice())], array_values(array_slice($stock['Appareils par statut']->total, 1)));
        $list = $this->rows($stock['Appareils, les plus anciens d\'abord']);
        $this->assertSame([$old->imei, 10], [$list[0]['imei'], $list[0]['days']]);
        $value = (int) Product::withoutGlobalScopes()->get()->sum(fn ($p) => $p->quantity * $p->average_cost);
        $this->assertSame($value, $this->rows($stock['Accessoires en stock'])[0]['value']);
        $this->assertCount(1, $this->rows($stock['Accessoires à commander']));

        $this->gerantA->givePermissionTo('rapports.voir');
        $mine = $this->report('stock', $this->gerantA, ['boutiques' => [$this->b->id]]);
        $this->assertSame(2, $mine['Appareils par statut']->total['count']);
        foreach ($mine as $section) {
            $this->assertSame([], array_intersect(['value', 'cost', 'shop'], array_keys($section->columns)));
        }
        $this->assertArrayNotHasKey('Accessoires en stock', $this->report('stock', input: ['statut' => 'a_reparer']));
        $this->assertCount(1, $this->rows($this->report('stock', input: ['statut' => 'a_reparer'])['Appareils, les plus anciens d\'abord']));
    }

    public function test_trocs_et_dettes_recoupent_les_credits(): void
    {
        $this->trade($this->creditDevice($this->a));
        $plan = $this->credit($this->a);
        $other = Customer::factory()->create(['name' => 'Zadi Marie', 'phone' => '0708091011']);
        $this->customer = $other;
        $second = $this->credit($this->b);
        $this->travelTo('2027-02-20 09:00:00');

        $sections = $this->report('trocs-dettes', input: ['du' => '2026-12-01', 'au' => '2026-12-31']);
        $trades = $sections['Trocs de la période'];
        $this->assertSame([150000, 100000, 50000], [$trades->total['price'], $trades->total['final'], $trades->total['topup']]);
        $this->assertCount(1, $this->rows($trades));

        $debts = $sections['Dettes des clients'];
        $plans = CreditPlan::withoutGlobalScopes()->get();
        $this->assertSame($plans->sum(fn ($p) => $p->owed()), $debts->total['owed']);
        $this->assertSame($debts->total['owed'], $debts->total['balance'] + $debts->total['penalty']);
        $this->assertGreaterThan(0, $debts->total['penalty']);

        $one = $this->rows($this->report('trocs-dettes', input: ['client' => '08091011'])['Dettes des clients']);
        $this->assertSame([$second->fresh()->owed(), 'Zadi Marie'], [$one[0]['owed'], $one[0]['customer']]);
        $this->assertCount(1, $one);
        $this->assertCount(0, $this->rows($this->report('trocs-dettes', input: ['client' => '%'])['Dettes des clients']));

        $this->gerantA->givePermissionTo('rapports.voir');
        $this->assertSame($plan->fresh()->owed(), $this->report('trocs-dettes', $this->gerantA, ['boutiques' => [$this->b->id]])['Dettes des clients']->total['owed']);
    }

    public function test_dettes_fournisseurs_recoupent_le_grand_livre(): void
    {
        $terms = [];
        $this->purchaseOf($this->grossiste, 70000, $terms + ['due_on' => '2026-12-12']);
        $this->purchaseOf($this->grossiste, 40000, $terms + ['due_on' => '2026-12-30']);
        $late = $this->purchaseOf($this->grossiste, 30000, $terms + ['due_on' => '2026-12-11', 'shop_id' => $this->b->id]);
        $paid = $this->purchaseOf($other = $this->supplier(), 25000);
        $this->payOutside($paid, 25000);
        $this->travelTo('2026-12-12 09:00:00');

        $section = $this->report('dettes-fournisseurs')['Comptes fournisseurs'];
        $this->assertSame((int) SupplierLedgerEntry::withoutGlobalScopes()->sum('amount'), $section->total['balance']);
        $rows = collect($this->rows($section))->keyBy('shop');
        $a = $rows[$this->a->displayName()];
        $this->assertSame([110000, 0, null, 70000, 110000], [$a['due'], $a['late'], $a['days'], $a['week'], $a['month']]);
        $b = $rows[$this->b->displayName()];
        $this->assertSame([30000, 30000, 1], [$b['due'], $b['late'], $b['days']]);
        $this->assertCount(2, $rows);
        $this->assertCount(1, $this->rows($this->report('dettes-fournisseurs', input: ['etat' => 'retard'])['Comptes fournisseurs']));
        $this->assertCount(0, $this->rows($this->report('dettes-fournisseurs', input: ['fournisseur' => $other->id])['Comptes fournisseurs']));
        $this->assertSame($this->b->id, $late->shop_id);
    }

    public function test_achats_et_qualite(): void
    {
        [$sold, $back] = [$this->boughtDevice(['sale_price' => 150000], cost: 100000), $this->boughtDevice(cost: 80000)];
        $this->purchaseOf($this->supplier(['name' => 'Autre']), 10000);
        $line = $this->sendBack([$back->imei])->lines()->sole();
        app(AnswerSupplierReturnLine::class)->handle($this->gerantA, $line, SupplierReturnOutcome::Avoir, ['credit_amount' => 80000, 'idempotency_key' => (string) Str::uuid()]);
        $this->travelTo('2027-01-05 09:00:00');
        $this->sell(['imeis' => [$sold->imei], 'payments' => $this->cash(150000)]);

        $section = $this->report('achats-qualite', input: ['du' => '2026-12-01', 'au' => '2026-12-31'])['Achats de la période'];
        $row = $this->rows($section)[0];
        $this->assertSame(['Grossiste Adjamé', 2, 180000, 2, 1, 80000, 1, 50000],
            [$row['supplier'], $row['invoices'], $row['amount'], $row['phones'], $row['returned'], $row['credit'], $row['sold'], $row['profit']]);
        $this->assertEqualsWithDelta(50, $row['rate'], 0.01);
        $this->assertSame(190000, $section->total['amount']);
        $this->assertSame([], $this->rows($this->report('achats-qualite')['Achats de la période']));
        $this->assertSame([], $this->rows($this->report('achats-qualite', input: ['du' => '2026-12-01', 'au' => '2026-12-31', 'etat' => 'neuf'])['Achats de la période']));
    }

    public function test_comparaison_des_boutiques_egale_le_benefice(): void
    {
        $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        $this->trade($this->creditDevice($this->a));
        $this->credit($this->b);
        $section = $this->report('boutiques')['Boutiques'];
        $rows = collect($this->rows($section))->keyBy('shop');
        $this->assertSame([400000, 2, 100000, 1, 0], array_values(array_intersect_key($rows[$this->a->displayName()], array_flip(['revenue', 'phones', 'profit', 'trades', 'credits']))));
        $this->assertSame([1, 50000], [$rows[$this->b->displayName()]['credits'], $rows[$this->b->displayName()]['profit']]);
        $this->assertSame($this->report('benefice')['Total de la période']->total['profit'], $section->total['profit']);
    }

    public function test_droits_et_boutiques_lisibles(): void
    {
        $keys = fn ($user) => array_map(fn ($r) => $r->key(), ReportRegistry::for($user));
        $this->assertSame([], $keys($this->gerantA));
        $this->gerantA->givePermissionTo('rapports.voir');
        $this->assertSame(['caisse', 'stock', 'trocs-dettes'], $keys($this->gerantA->fresh()));
        $this->gerantA->givePermissionTo('fournisseurs.payer');
        $this->assertSame(['caisse', 'stock', 'trocs-dettes', 'dettes-fournisseurs'], $keys($this->gerantA->fresh()));
        $this->gerantA->givePermissionTo('marges.voir');
        $this->assertSame(['evolution', 'caisse', 'benefice', 'stock', 'trocs-dettes', 'dettes-fournisseurs', 'achats-qualite'], $keys($this->gerantA->fresh()));
        $this->assertCount(8, $keys($this->patron));

        $report = ReportRegistry::find('caisse');
        $this->actAs($this->gerantA);
        $this->assertSame([$this->a->id], ReportFilters::fromInput($report, $this->gerantA, ['boutiques' => [$this->b->id]])->shopIds);
        $this->actAs($this->patron);
        $this->assertCount(2, ReportFilters::fromInput($report, $this->patron, [])->shopIds);
        app(ShopContext::class)->select($this->b->id);
        $this->assertSame([$this->b->id], ReportFilters::fromInput($report, $this->patron, ['boutiques' => 'x', 'date' => ['y']])->shopIds);
        $filters = ReportFilters::fromInput(ReportRegistry::find('benefice'), $this->patron, ['du' => '2026-02-31', 'au' => '2026-11-15']);
        $this->assertSame(['2026-11-01', '2026-11-15'], [$filters->from->toDateString(), $filters->to->toDateString()]);
    }
}
