<?php

namespace Tests\Feature;

use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\RecordInventoryCount;
use App\Actions\Stock\RecordInventoryScan;
use App\Actions\Stock\RecordPurchase;
use App\Actions\Stock\SettleTransfer;
use App\Actions\Stock\ValidateInventory;
use App\Enums\DeviceStatus;
use App\Enums\InventoryStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\InventoryScan;
use App\Models\PhoneModel;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTransfers;
use Tests\TestCase;

/**
 * Points mineurs de la revue finale de l'étape 3.
 */
class ReviewMinorsStage3Test extends TestCase
{
    use BuildsTransfers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShops();
    }

    /**
     * Simule un inventaire ouvert (et validé en base) par quelqu'un d'autre juste après le contrôle préalable,
     * au moment où l'action ouvre sa transaction : le contrôle refait sous verrou doit le voir.
     */
    private function inventoryOpensAtTransactionStart(int $shopId): void
    {
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $shopId) {
            if ($done) {
                return;
            }
            $done = true;
            DB::table('inventories')->insert([
                'shop_id' => $shopId, 'status' => InventoryStatus::Ouvert->value, 'opened_by' => $this->patron->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    private function assertRefused(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Une règle de stock aurait dû refuser.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('shop', $e->errors);
        }
    }

    public function test_envoi_revoit_l_inventaire_sous_verrou(): void
    {
        $device = $this->deviceIn($this->a);
        $this->inventoryOpensAtTransactionStart($this->b->id);

        $this->assertRefused(fn () => $this->send([$device->imei]));
        $this->assertSame(DeviceStatus::EnStock, $device->fresh()->status);
    }

    public function test_reception_revoit_l_inventaire_sous_verrou(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $this->actAs($this->gerantB);
        $this->inventoryOpensAtTransactionStart($this->b->id);

        $this->assertRefused(fn () => app(ReceiveTransfer::class)->handle($this->gerantB, $transfer, []));
    }

    public function test_reglement_revoit_l_inventaire_sous_verrou(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $this->actAs($this->gerantB);
        $transfer = app(ReceiveTransfer::class)->handle($this->gerantB, $transfer, ['missing_item_ids' => $transfer->items()->pluck('id')->all()]);
        $this->actAs($this->patron);
        $this->inventoryOpensAtTransactionStart($this->a->id);

        $this->assertRefused(fn () => app(SettleTransfer::class)->handle($this->patron, $transfer, [$transfer->items()->value('id') => 'retour'], 'note'));
    }

    public function test_arrivage_revoit_l_inventaire_sous_verrou(): void
    {
        $this->actAs($this->patron);
        $this->inventoryOpensAtTransactionStart($this->a->id);

        $this->assertRefused(fn () => app(RecordPurchase::class)->handle($this->patron, [
            'shop_id' => $this->a->id, 'supplier_id' => Supplier::factory()->create()->id, 'invoice_number' => null,
            'purchased_on' => '2026-12-19', 'idempotency_key' => (string) Str::uuid(),
            'devices' => [['phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => '490154203237518',
                'condition' => 'occasion', 'acquisition_cost' => 50000]],
        ]));
        $this->assertSame(0, Device::withoutGlobalScopes()->count());
    }

    public function test_deux_scans_simultanes_du_meme_imei_sans_erreur(): void
    {
        $this->actAs($this->gerantB);
        $inventory = app(OpenInventory::class)->handle($this->gerantB, $this->b->id);

        // Le second envoi (double Entrée) insère la même ligne entre la lecture et l'écriture du premier.
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $inventory) {
            if (! $done && str_contains($query->sql, 'from `inventory_scans`')) {
                $done = true;
                DB::table('inventory_scans')->insert(['inventory_id' => $inventory->id, 'imei' => '490154203237518', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $scan = app(RecordInventoryScan::class)->handle($inventory, '490154203237518');

        $this->assertSame('490154203237518', $scan->imei);
        $this->assertSame(1, InventoryScan::where('inventory_id', $inventory->id)->count());
    }

    public function test_reception_renvoyee_apres_succes_redirige_vers_la_fiche(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $item = $transfer->items()->sole();
        $this->actingAs($this->gerantB)->post("/transferts/{$transfer->id}/reception", ['received_devices' => [$item->id]]);

        $this->post("/transferts/{$transfer->id}/reception", ['received_devices' => [$item->id]])
            ->assertRedirect("/transferts/{$transfer->id}")
            ->assertSessionHas('warning', 'Ce transfert a déjà été reçu ou annulé.');
        $this->get("/transferts/{$transfer->id}/reception")->assertRedirect("/transferts/{$transfer->id}");
    }

    public function test_annulation_ou_reglement_renvoyes_redirigent_vers_la_fiche(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $this->actingAs($this->gerantA)->patch("/transferts/{$transfer->id}/annuler");

        $this->patch("/transferts/{$transfer->id}/annuler")
            ->assertRedirect("/transferts/{$transfer->id}")->assertSessionHas('warning');
        $this->actingAs($this->patron)->get("/transferts/{$transfer->id}/reglement")
            ->assertRedirect("/transferts/{$transfer->id}")->assertSessionHas('warning');
    }

    public function test_un_tiers_recoit_toujours_un_refus(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);

        $this->actingAs($this->gerantA)->post("/transferts/{$transfer->id}/reception")->assertForbidden();
    }

    public function test_pas_de_lien_vers_un_transfert_pour_un_vendeur(): void
    {
        $device = $this->deviceIn($this->a);
        $transfer = $this->send([$device->imei]);
        $this->actAs($this->gerantB);
        app(ReceiveTransfer::class)->handle($this->gerantB, $transfer, []);
        $vendeur = User::factory()->vendeur($this->b)->create();

        $this->actingAs($vendeur)->get("/appareils/{$device->id}")->assertOk()
            ->assertSee('Transfert reçu')->assertSee($transfer->number)
            ->assertDontSee(route('transferts.show', $transfer));
        $this->actingAs($this->gerantB)->get("/appareils/{$device->id}")->assertSee(route('transferts.show', $transfer));
    }

    public function test_pas_de_lien_vers_un_inventaire_pour_un_vendeur(): void
    {
        $chargeur = Accessory::factory()->create();
        $product = $this->productIn($this->b, $chargeur, 5);
        $this->actAs($this->gerantB);
        $inventory = app(OpenInventory::class)->handle($this->gerantB, $this->b->id);
        app(RecordInventoryCount::class)->handle($inventory, $chargeur->id, 4, 'casse');
        app(ValidateInventory::class)->handle($this->gerantB, $inventory);
        $vendeur = User::factory()->vendeur($this->b)->create();

        $this->actingAs($vendeur)->get("/stock/accessoires/{$product->id}")->assertOk()
            ->assertSee('casse')->assertDontSee(route('inventaires.show', $inventory));
        $this->assertInstanceOf(Inventory::class, $inventory);
    }
}
