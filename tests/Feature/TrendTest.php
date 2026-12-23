<?php

namespace Tests\Feature;

use App\Actions\Cash\RecordExpense;
use App\Actions\Sales\CancelSale;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Support\Reports\Trend;
use App\Support\Reports\TrendPeriod;
use App\Support\Reports\TrendSignals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\Feature\Concerns\ReadsReports;
use Tests\TestCase;

class TrendTest extends TestCase
{
    use BuildsCredits, BuildsSuppliers, ReadsReports, RefreshDatabase;

    private function period(string $key, string $today): array
    {
        $p = TrendPeriod::of($key, CarbonImmutable::parse($today));
        $d = fn ($date) => $date->toDateString();

        return [$d($p->from), $d($p->to), $d($p->previousFrom), $d($p->previousTo), count($p->steps), $d($p->steps[0]['from']), $d($p->steps[count($p->steps) - 1]['to'])];
    }

    public function test_periodes_comparees_au_meme_nombre_de_jours(): void
    {
        $this->assertSame(['2026-12-01', '2026-12-12', '2026-11-01', '2026-11-12', 12, '2026-01-01', '2026-12-12'], $this->period('mois', '2026-12-12'));
        $this->assertSame(['2027-03-01', '2027-03-31', '2027-02-01', '2027-02-28', 12, '2026-04-01', '2027-03-31'], $this->period('mois', '2027-03-31'));
        $this->assertSame(['2027-02-01', '2027-02-28', '2027-01-01', '2027-01-31', 12, '2026-03-01', '2027-02-28'], $this->period('mois_dernier', '2027-03-31'));
        $this->assertSame(['2026-12-21', '2026-12-23', '2026-12-14', '2026-12-16', 12, '2026-10-05', '2026-12-23'], $this->period('semaine', '2026-12-23'));
        $this->assertSame(['2026-11-24', '2026-12-23', '2026-10-25', '2026-11-23', 30, '2026-11-24', '2026-12-23'], $this->period('jours', '2026-12-23'));
    }

    /** Chiffres de base sans aucun signal. */
    private function figures(array $changes = []): array
    {
        return $changes + ['sales' => 1000, 'salesBefore' => 1000, 'soldBefore' => 10, 'profit' => 200, 'profitBefore' => 200, 'expenses' => 100, 'expensesBefore' => 100,
            'debt' => 1000, 'overdue' => 0, 'stockValue' => 1000, 'stockValueBefore' => 1000, 'dormantValue' => 0, 'sellableValue' => 1000, 'dormantDays' => 60, 'shortages' => [], 'shops' => []];
    }

    public static function thresholds(): array
    {
        $shop = fn (int $profit, int $sold = 10) => ['shops' => [['shop' => 'A', 'profit' => $profit, 'profitBefore' => 100, 'soldBefore' => $sold], ['shop' => 'B', 'profit' => 1, 'profitBefore' => 0, 'soldBefore' => 0]]];

        return [
            'ventes' => [['sales' => 900, 'profit' => 180], ['sales' => 901, 'profit' => 181], 'Les ventes baissent de 10'],
            'ventes, trop peu avant' => [['sales' => 900, 'profit' => 180], ['sales' => 100, 'profit' => 20, 'soldBefore' => 9], 'Les ventes baissent'],
            'marge' => [['profit' => 170], ['profit' => 171], 'La marge baisse'],
            'dépenses' => [['expenses' => 110], ['expenses' => 109], 'Les dépenses montent'],
            'dépenses, bénéfice qui suit' => [['expenses' => 120, 'profit' => 219], ['expenses' => 120, 'profit' => 220], 'Les dépenses montent'],
            'retards' => [['overdue' => 200], ['overdue' => 199], 'de la dette des clients est en retard'],
            'stock qui dort' => [['dormantValue' => 200], ['dormantValue' => 199], 'dort depuis plus de 60 jours'],
            'stock qui grossit' => [['stockValue' => 1200], ['stockValue' => 1199], 'Le stock grossit'],
            'stock et ventes ensemble' => [['stockValue' => 1200, 'sales' => 1099, 'profit' => 220], ['stockValue' => 1200, 'sales' => 1100, 'profit' => 220], 'Le stock grossit'],
            'boutique' => [$shop(80), $shop(81), 'A décroche'],
            'boutique, trop peu avant' => [$shop(0), $shop(0, 9), 'A décroche'],
        ];
    }

    #[DataProvider('thresholds')]
    public function test_seuils_des_signaux(array $over, array $under, string $text): void
    {
        $signals = array_column(TrendSignals::for($this->figures($over)), 'text');
        $this->assertCount(1, $signals);
        $this->assertStringContainsString($text, $signals[0]);
        $this->assertSame([], TrendSignals::for($this->figures($under)));
    }

    public function test_aucun_signal_ni_pourcentage_sans_passe(): void
    {
        $empty = array_map(fn ($v) => is_array($v) ? [] : 0, $this->figures());
        $this->assertSame([], TrendSignals::for($empty));
        $this->assertNull(TrendSignals::change(500, 0));
        $this->assertStringContainsString('-', TrendSignals::for($this->figures(['profit' => -50]))[0]['text']);
    }

    public function test_chiffres_courbes_et_stock_recoupent_les_rapports(): void
    {
        $this->travelTo('2026-11-05 10:00:00');
        $this->setUpSales();
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 1000000);
        $model = PhoneModel::factory()->create(['name' => 'Galaxy A15']);
        $purchase = fn (int $n, int $cost) => $this->purchaseOf($this->supplier(), 1, ['devices' => array_map(fn () => [
            'phone_model_id' => $model->id, 'imei' => (string) ++$this->imeiSerial, 'condition' => 'occasion', 'acquisition_cost' => $cost], range(1, $n))]);
        $devices = Device::withoutGlobalScopes()->where('purchase_id', $purchase(5, 100000)->id)->orderBy('id')->get();
        $devices->each->update(['sale_price' => 150000]);
        $november = $this->sell(['imeis' => [$devices[0]->imei], 'payments' => $this->cash(150000)]);

        $this->travelTo('2026-12-08 10:00:00');
        $this->sell(['imeis' => [$devices[1]->imei], 'payments' => $this->cash(150000)]);
        $this->sell(['imeis' => [$devices[2]->imei], 'payments' => $this->cash(150000)]);
        $this->identify($this->a);
        $plan = $this->signCredit($this->prepareCredit($devices[3]));
        $this->actAs($this->patron);
        app(RecordExpense::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 30000, 'Loyer', null, 'd1');
        app(CancelSale::class)->handle($this->patron, $november, 'Erreur');

        $this->travelTo('2026-12-20 10:00:00');
        $this->actAs($this->patron);
        $trend = new Trend([$this->a->id, $this->b->id], TrendPeriod::of('mois', CarbonImmutable::today()));
        [$nov, $dec] = array_slice($trend->steps, -2);

        $this->assertSame([150000, 50000, 1, 4, 400000, 500000], [$nov['sales'], $nov['profit'], $nov['phones'], $nov['stockDevices'], $nov['stockValue'], $nov['supplierDebt']]);
        // Décembre : trois téléphones remis, un repris par l'annulation.
        $this->assertSame([300000, 100000, 2, 2, 1, 0], [$dec['sales'], $dec['profit'], $dec['phones'], $dec['cashSales'], $dec['credits'], $dec['trades']]);
        $this->assertSame([30000, 70000, 150000 * 2 + 60000 - 150000], [$dec['expenses'], $dec['result'], $dec['income']]);
        $this->assertSame([90000, 2, 200000], [$dec['customerDebt'], $dec['stockDevices'], $dec['stockValue']]);
        $this->assertSame($plan->balance(), $dec['customerDebt']);
        $this->assertSame([5, -1], [$nov['flow_entrees'], $nov['flow_ventes']]);
        $this->assertSame([0, -2], [$dec['flow_entrees'], $dec['flow_ventes']]);
        foreach (range(1, 11) as $i) {
            $flows = array_sum(array_filter($trend->steps[$i], fn ($k) => str_starts_with($k, 'flow_'), ARRAY_FILTER_USE_KEY));
            $this->assertSame($trend->steps[$i]['stockDevices'], $trend->steps[$i - 1]['stockDevices'] + $flows);
        }

        // La somme des mois est le total de l'année, et le mois est celui du rapport.
        $year = $this->report('benefice', input: ['du' => '2026-01-01', 'au' => '2026-12-31'])['Total de la période']->total;
        $this->assertSame([$year['revenue'], $year['profit']], [array_sum(array_column($trend->steps, 'sales')), array_sum(array_column($trend->steps, 'profit'))]);
        $this->assertSame([300000, 150000, 100.0], [$trend->kpis[0]['value'], $trend->kpis[0]['before'], $trend->kpis[0]['change']]);

        $this->assertSame(['Samsung Galaxy A15', 2, 100000, 2], [str_replace($model->brand, 'Samsung', $trend->topModels[0]['model']), ...array_slice(array_values($trend->topModels[0]), 1, 1), $trend->topModels[0]['profit'], $trend->topModels[0]['stock']]);
        // Trois vendus nets en 30 jours moins l'annulation : pas encore de rupture annoncée ; 2 en stock à 2 par mois = 30 jours.
        $this->assertSame(30, $trend->coverage);
        $this->assertSame([], $trend->signals);
        $this->assertSame([], $trend->dormant);

        // 45 jours après l'entrée rien ne dort, 61 jours après si.
        $this->travelTo('2027-01-05 10:00:00');
        $sections = $this->report('evolution');
        $this->assertSame([[2, 200000, 61]], array_map(fn ($r) => [$r['units'], $r['value'], $r['days']], $this->rows($sections['Les modèles qui dorment'])));
        $this->assertStringContainsString('dort depuis plus de 60 jours', implode(' ', array_column($this->rows($sections['À surveiller']), 'text')));
        $this->assertCount(13, $sections);
    }
}
