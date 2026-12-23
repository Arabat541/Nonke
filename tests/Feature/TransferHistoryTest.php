<?php

namespace Tests\Feature;

use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\RecordInventoryCount;
use App\Actions\Stock\RecordPurchase;
use App\Actions\Stock\ValidateInventory;
use App\Enums\InventoryStatus;
use App\Enums\TransferStatus;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Support\ActivityPresenter;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTransfers;
use Tests\TestCase;

class TransferHistoryTest extends TestCase
{
    use BuildsTransfers, RefreshDatabase;

    public function test_fin_d_etape_un_telephone_passe_d_une_boutique_a_l_autre(): void
    {
        $this->setUpShops();
        $this->actAs($this->patron);
        app(RecordPurchase::class)->handle($this->patron, [
            'shop_id' => $this->a->id, 'supplier_id' => Supplier::factory()->create(['name' => 'Grossiste Adjamé'])->id, 'invoice_number' => null,
            'purchased_on' => '2026-12-19', 'idempotency_key' => (string) Str::uuid(),
            'devices' => [['phone_model_id' => PhoneModel::factory()->create(['brand' => 'Samsung', 'name' => 'Galaxy A15'])->id,
                'imei' => '490154203237518', 'condition' => 'occasion', 'acquisition_cost' => 70000, 'sale_price' => 95000]],
        ]);
        $device = Device::withoutGlobalScopes()->sole();

        $transfer = $this->send([$device->imei]);
        $this->actAs($this->gerantB);
        app(ReceiveTransfer::class)->handle($this->gerantB, $transfer, []);

        $this->actingAs($this->gerantB)->get("/appareils/{$device->id}")->assertOk()
            ->assertSee('Transfert reçu')->assertSee('de '.$this->a->displayName())
            ->assertSee($transfer->number)->assertSee(route('transferts.show', $transfer))
            ->assertSee(fcfa(95000))->assertDontSee('Grossiste Adjamé');

        $this->actingAs($this->patron)->get("/appareils/{$device->id}")->assertOk()
            ->assertSee('Achat')->assertSee('Grossiste Adjamé')
            ->assertSee('Transfert envoyé')->assertSee('vers '.$this->b->displayName())
            ->assertSee('Transfert reçu');
    }

    public function test_fin_d_etape_un_inventaire_regle_un_ecart(): void
    {
        $this->setUpShops();
        $chargeur = Accessory::factory()->create(['name' => 'Chargeur USB-C']);
        $product = $this->productIn($this->b, $chargeur, 10);
        $this->actAs($this->gerantB);
        $inventory = app(OpenInventory::class)->handle($this->gerantB, $this->b->id);
        app(RecordInventoryCount::class)->handle($inventory, $chargeur->id, 9, 'casse');
        app(ValidateInventory::class)->handle($this->gerantB, $inventory);

        $this->get("/stock/accessoires/{$product->id}")->assertOk()
            ->assertSee('Ajustement')->assertSee('casse')->assertSee('Inventaire du')
            ->assertSee(route('inventaires.show', $inventory));
    }

    public function test_journal_affiche_transferts_et_inventaires(): void
    {
        $this->setUpShops();
        $this->assertSame('Transferts', ActivityPresenter::logName('transfert'));
        $this->assertSame('Inventaires', ActivityPresenter::logName('inventaire'));

        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $log = Activity::withoutGlobalScopes()->where('log_name', 'transfert')->sole();
        $changes = ActivityPresenter::changes('transfert', $log->properties->toArray());
        $this->assertContains(['label' => 'Transfert', 'old' => '', 'new' => $transfer->number], $changes);
        $this->assertContains(['label' => 'Destination', 'old' => '', 'new' => $this->b->displayName()], $changes);

        $rows = ActivityPresenter::changes('inventaire', ['gaps' => ['perdu' => 2, 'ajuste' => 1]]);
        $this->assertSame([['label' => 'Écarts', 'old' => '', 'new' => '2 perdus, 1 ajusté']], $rows);

        $this->actingAs($this->patron)->get('/journal?log_name=transfert')->assertOk()->assertSee('Transfert envoyé')->assertSee($transfer->number);
    }

    public function test_demo_seeder_cree_un_transfert_en_alerte(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->assertTrue(StockTransfer::withoutGlobalScopes()->get()->contains(fn ($t) => $t->isAlert()));
        $inventory = Inventory::withoutGlobalScopes()->where('status', InventoryStatus::Valide)->sole();
        $this->assertTrue($inventory->lines()->where('outcome', '!=', 'ok')->exists());
        $this->assertTrue(StockTransfer::withoutGlobalScopes()->where('status', TransferStatus::Recu)->exists());

        foreach (Product::withoutGlobalScopes()->get() as $product) {
            $this->assertSame((int) $product->movements()->withoutGlobalScopes()->sum('quantity'), $product->quantity);
        }
    }
}
