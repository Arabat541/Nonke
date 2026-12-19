<?php

namespace Tests\Feature;

use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\CancelSale;
use App\Actions\Sales\ReviewDiscount;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Sale;
use App\Models\StockMovement;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsSales;
use Tests\TestCase;

class SaleHistoryTest extends TestCase
{
    use BuildsSales, RefreshDatabase;

    /** Vente en attente : remise de 40 000 sur 256 000, au-dessus du plafond de 5 %. */
    private function pending(): array
    {
        $this->setUpSales();
        $device = $this->deviceIn($this->a);
        $product = $this->productIn($this->a);
        $sale = $this->sell(['imeis' => [$device->imei], 'accessories' => [['product_id' => $product->id, 'quantity' => 2]], 'discount' => 40000]);

        return [$sale, $device, $product];
    }

    public function test_fin_d_etape_une_vente_complete_imprimee_stock_a_jour(): void
    {
        $this->setUpSales();
        $device = $this->deviceIn($this->a);
        $product = $this->productIn($this->a, quantity: 10);

        $sale = $this->sell([
            'imeis' => [$device->imei], 'accessories' => [['product_id' => $product->id, 'quantity' => 2]], 'discount' => 10000,
            'payments' => [['method' => 'especes', 'amount' => 150000], ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'W1', 'amount' => 96000]],
        ]);

        $this->assertSame(SaleStatus::Payee, $sale->status);
        $this->get(route('ventes.ticket', $sale))->assertOk()->assertSee('ABG-V00001')->assertSee(fcfa(246000));
        $this->assertSame(DeviceStatus::Vendu, $device->fresh()->status);
        $this->assertSame(8, $product->fresh()->quantity);

        $this->get(route('appareils.show', $device))->assertOk()
            ->assertSee('Vente')->assertSee('ABG-V00001')->assertSee(route('ventes.show', $sale));
        $this->assertQuantitiesMatchMovements();
    }

    public function test_historique_appareil_reserve_puis_abandonne(): void
    {
        [$sale, $device] = $this->pending();

        $this->get(route('appareils.show', $device))->assertOk()
            ->assertSee('Réservé')->assertSee(route('ventes.show', $sale));

        app(AbandonSale::class)->handle($this->vendeurA, $sale);

        $this->get(route('appareils.show', $device))->assertOk()
            ->assertSee('Vente')->assertSee('Annulation de vente')->assertSee('Vente abandonnée')
            ->assertSee(route('ventes.show', $sale));
        $this->assertSame(2, StockMovement::where('item_type', 'device')->where('item_id', $device->id)->whereIn('type', ['vente', 'annulation'])->count());
    }

    public function test_filtre_reserve_du_stock(): void
    {
        [, $device] = $this->pending();
        $autre = $this->deviceIn($this->a);

        $this->get('/stock?statut=reserve')->assertOk()->assertSee($device->imei)->assertDontSee($autre->imei);
        $this->get('/stock')->assertOk()->assertDontSee($device->imei)->assertSee($autre->imei)
            ->assertSee('Réservé');
    }

    public function test_journal_affiche_les_ventes(): void
    {
        [$sale] = $this->pending();
        app(ReviewDiscount::class)->handle($this->gerantA, $sale, true);

        $refused = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'discount' => 50000]);
        app(ReviewDiscount::class)->handle($this->gerantA, $refused, false, 'Trop élevée');

        $abandoned = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'discount' => 50000]);
        app(AbandonSale::class)->handle($this->vendeurA, $abandoned);

        $paid = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        app(CancelSale::class)->handle($this->patron, $paid, 'Client revenu sur sa décision');

        Customer::factory()->create(['name' => 'Kouassi Aya']);
        $this->actAs($this->patron);

        $this->get(route('journal.index'))->assertOk()
            ->assertSee('Remise accordée')->assertSee('Remise validée')->assertSee('Remise refusée')
            ->assertSee('Vente abandonnée')->assertSee('Vente annulée')
            ->assertSee('Client revenu sur sa décision')->assertSee('Trop élevée')
            ->assertSee(fcfa(40000))->assertSee('ABG-V00001')
            ->assertSee('Kouassi Aya')->assertSee('Clients');
    }

    public function test_demo_seeder_cree_des_ventes(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $paid = Sale::withoutGlobalScopes()->where('status', SaleStatus::Payee)->pluck('shop_id')->unique();
        $this->assertCount(2, $paid);
        $this->assertGreaterThanOrEqual(1, Sale::withoutGlobalScopes()->where('status', SaleStatus::EnAttente)->count());
        $this->assertGreaterThanOrEqual(1, Sale::withoutGlobalScopes()->where('status', SaleStatus::Annulee)->count());
        $this->assertGreaterThanOrEqual(2, Customer::count());
        $this->assertGreaterThanOrEqual(1, Device::withoutGlobalScopes()->where('status', DeviceStatus::Reserve)->count());
        $this->assertSame(0, Sale::withoutGlobalScopes()->where('status', SaleStatus::Payee)->whereNull('number')->count());
        $this->assertQuantitiesMatchMovements();
    }
}
