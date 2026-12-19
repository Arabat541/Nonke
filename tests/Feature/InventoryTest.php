<?php

namespace Tests\Feature;

use App\Actions\Stock\CancelInventory;
use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\RecordInventoryCount;
use App\Actions\Stock\RecordInventoryScan;
use App\Actions\Stock\ReviewInventory;
use App\Actions\Stock\ValidateInventory;
use App\Enums\DeviceStatus;
use App\Enums\InventoryStatus;
use App\Enums\MovementType;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTransfers;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use BuildsTransfers, RefreshDatabase;

    private Accessory $chargeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShops();
        $this->chargeur = Accessory::factory()->create(['name' => 'Chargeur USB-C']);
    }

    private function open(): Inventory
    {
        $this->actAs($this->gerantB);

        return app(OpenInventory::class)->handle($this->gerantB, $this->b->id);
    }

    private function scan(Inventory $inventory, string $imei): void
    {
        app(RecordInventoryScan::class)->handle($inventory, $imei);
    }

    private function countAccessory(Inventory $inventory, Accessory $accessory, int $counted, ?string $reason = null): void
    {
        app(RecordInventoryCount::class)->handle($inventory, $accessory->id, $counted, $reason);
    }

    private function validate(Inventory $inventory): Inventory
    {
        return app(ValidateInventory::class)->handle($this->gerantB, $inventory);
    }

    private function expectRule(string $field, callable $fn): void
    {
        try {
            $fn();
            $this->fail('Une règle de stock aurait dû refuser.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors, json_encode($e->errors));
        }
    }

    public function test_un_seul_inventaire_ouvert_par_boutique(): void
    {
        $this->open();

        $this->expectRule('shop', fn () => $this->open());
    }

    public function test_ouverture_refusee_si_transfert_en_transit(): void
    {
        $this->send([$this->deviceIn($this->a)->imei]);

        $this->expectRule('shop', fn () => $this->open());
    }

    public function test_ouverture_refusee_si_transfert_a_regler(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $this->actAs($this->gerantB);
        app(ReceiveTransfer::class)->handle($this->gerantB, $transfer, ['missing_item_ids' => $transfer->items()->pluck('id')->all()]);

        $this->expectRule('shop', fn () => $this->open());
    }

    public function test_scan_en_double_est_ignore(): void
    {
        $device = $this->deviceIn($this->b, ['imei' => '490154203237518']);
        $inventory = $this->open();

        $this->scan($inventory, '490 154 203 237 518');
        $this->scan($inventory, '490154203237518');

        $scan = $inventory->scans()->sole();
        $this->assertSame($device->id, $scan->device_id);
    }

    public function test_scan_imei_mal_forme_refuse(): void
    {
        $inventory = $this->open();

        $this->expectRule('imei', fn () => $this->scan($inventory, '1234'));
    }

    public function test_appareil_non_lu_devient_perdu(): void
    {
        $missing = $this->deviceIn($this->b);
        $present = $this->deviceIn($this->b, ['status' => DeviceStatus::AReparer]);
        $inventory = $this->open();
        $this->scan($inventory, $present->imei);

        $this->validate($inventory);

        $this->assertSame(DeviceStatus::Perdu, $missing->fresh()->status);
        $this->assertSame(DeviceStatus::AReparer, $present->fresh()->status);
        $loss = StockMovement::where('type', MovementType::Perte)->sole();
        $this->assertSame($missing->id, $loss->item_id);
        $this->assertSame(0, $loss->quantity);
        $this->assertStringStartsWith('Inventaire du', $loss->reason);
        $this->assertSame('inventory', $loss->document_type);
    }

    public function test_appareil_perdu_lu_est_retrouve(): void
    {
        $lost = $this->deviceIn($this->b, ['status' => DeviceStatus::Perdu]);
        $inventory = $this->open();
        $this->scan($inventory, $lost->imei);

        $this->validate($inventory);

        $this->assertSame(DeviceStatus::EnStock, $lost->fresh()->status);
        $this->assertSame(0, StockMovement::where('type', MovementType::Ajustement)->sole()->quantity);
    }

    public function test_imei_inconnu_vendu_ou_d_une_autre_boutique_sans_effet(): void
    {
        $elsewhere = $this->deviceIn($this->c);
        $sold = $this->deviceIn($this->b, ['status' => DeviceStatus::Vendu]);
        $inventory = $this->open();
        $this->scan($inventory, $elsewhere->imei);
        $this->scan($inventory, $sold->imei);
        $this->scan($inventory, '490154203237518');

        $review = app(ReviewInventory::class)->handle($inventory);
        $unknown = collect($review)->where('outcome', 'inconnu');
        $this->assertCount(3, $unknown);
        $this->assertFalse($unknown->contains(fn ($line) => str_contains($line['label'], 'Gamma')));

        $this->validate($inventory);
        $this->assertSame(DeviceStatus::EnStock, Device::withoutGlobalScopes()->find($elsewhere->id)->status);
        $this->assertSame($this->c->id, Device::withoutGlobalScopes()->find($elsewhere->id)->shop_id);
        $this->assertSame(DeviceStatus::Vendu, $sold->fresh()->status);
        $this->assertSame(3, $inventory->lines()->where('outcome', 'inconnu')->count());
    }

    public function test_ecart_accessoire_cree_un_ajustement_avec_motif(): void
    {
        $product = $this->productIn($this->b, $this->chargeur, 10, 1500);
        $inventory = $this->open();
        $this->countAccessory($inventory, $this->chargeur, 8, 'casse');

        $this->validate($inventory);

        $this->assertSame(8, $product->fresh()->quantity);
        $adjust = StockMovement::where('type', MovementType::Ajustement)->sole();
        $this->assertSame(-2, $adjust->quantity);
        $this->assertSame(1500, $adjust->unit_cost);
        $this->assertSame('casse', $adjust->reason);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_motif_obligatoire_pour_un_ecart(): void
    {
        $this->productIn($this->b, $this->chargeur, 10);
        $inventory = $this->open();
        $this->countAccessory($inventory, $this->chargeur, 8);

        $this->expectRule("reasons.{$this->chargeur->id}", fn () => $this->validate($inventory));
        $this->assertSame(InventoryStatus::Ouvert, $inventory->fresh()->status);
    }

    public function test_accessoire_non_compte_vaut_zero(): void
    {
        $product = $this->productIn($this->b, $this->chargeur, 3);
        $inventory = $this->open();

        $line = collect(app(ReviewInventory::class)->handle($inventory))->firstWhere('item_id', $product->id);
        $this->assertSame(0, $line['counted']);
        $this->assertSame(-3, $line['difference']);
    }

    public function test_accessoire_absent_de_la_boutique_cree_sa_ligne(): void
    {
        $housse = Accessory::factory()->create(['name' => 'Housse']);
        $inventory = $this->open();
        $this->countAccessory($inventory, $housse, 4, 'oubli d\'arrivage');

        $this->validate($inventory);

        $product = Product::where('accessory_id', $housse->id)->sole();
        $this->assertSame($this->b->id, $product->shop_id);
        $this->assertSame(4, $product->quantity);
        $this->assertSame(0, $product->average_cost);
        $this->assertNull($product->sale_price);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_lignes_figees_apres_validation(): void
    {
        $product = $this->productIn($this->b, $this->chargeur, 10, 1500);
        $product->update(['alert_threshold' => 9]);
        $inventory = $this->open();
        $this->countAccessory($inventory, $this->chargeur, 8, 'vol');

        $inventory = $this->validate($inventory);

        $this->assertSame(InventoryStatus::Valide, $inventory->status);
        $this->assertSame($this->gerantB->id, $inventory->validated_by);
        $line = $inventory->lines()->where('outcome', 'ajuste')->sole();
        $this->assertSame([10, 8, -2, 'vol'], [$line->expected, $line->counted, $line->difference, $line->reason]);
        $this->assertSame([['accessory' => 'Chargeur USB-C', 'quantity' => 8, 'threshold' => 9]], $inventory->below_threshold);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('log_name', 'inventaire')->where('shop_id', $this->b->id)->exists());
    }

    public function test_annulation_sans_effet_sur_le_stock(): void
    {
        $product = $this->productIn($this->b, $this->chargeur, 10);
        $device = $this->deviceIn($this->b);
        $inventory = $this->open();
        $this->countAccessory($inventory, $this->chargeur, 2, 'x');

        app(CancelInventory::class)->handle($this->gerantB, $inventory);

        $this->assertSame(InventoryStatus::Annule, $inventory->fresh()->status);
        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(DeviceStatus::EnStock, $device->fresh()->status);
        $this->open();
    }

    public function test_validation_refusee_si_deja_validee(): void
    {
        $inventory = $this->open();
        $this->validate($inventory);

        $this->expectRule('inventory', fn () => $this->validate($inventory));
        $this->expectRule('inventory', fn () => $this->scan($inventory, '490154203237518'));
    }

    public function test_quantite_egale_somme_des_mouvements(): void
    {
        $this->productIn($this->b, $this->chargeur, 10);
        $other = Accessory::factory()->create();
        $this->productIn($this->b, $other, 1);
        $inventory = $this->open();
        $this->countAccessory($inventory, $this->chargeur, 12, 'erreur de saisie');
        $this->countAccessory($inventory, $other, 0, 'vol');

        $this->validate($inventory);

        $this->assertQuantitiesMatchMovements();
    }
}
