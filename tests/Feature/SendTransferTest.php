<?php

namespace Tests\Feature;

use App\Actions\Stock\CancelTransfer;
use App\Actions\Stock\RecordPurchase;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\Inventory;
use App\Models\PhoneModel;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTransfers;
use Tests\TestCase;

class SendTransferTest extends TestCase
{
    use BuildsTransfers, RefreshDatabase;

    private Accessory $chargeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShops();
        $this->chargeur = Accessory::factory()->create(['name' => 'Chargeur USB-C']);
    }

    private function expectRule(string $field, callable $fn, ?string $mustNotContain = null): void
    {
        try {
            $fn();
            $this->fail('Une règle de stock aurait dû refuser.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors, json_encode($e->errors));
            if ($mustNotContain !== null) {
                $this->assertStringNotContainsString($mustNotContain, implode(' ', $e->errors));
            }
        }
    }

    public function test_envoi_passe_les_appareils_en_transit(): void
    {
        $device = $this->deviceIn($this->a, ['status' => DeviceStatus::PretAVendre]);

        $transfer = $this->send([$device->imei]);

        $device->refresh();
        $this->assertSame(DeviceStatus::EnTransit, $device->status);
        $this->assertSame($this->a->id, $device->shop_id);
        $this->assertSame(120000, $device->sale_price);
        $this->assertFalse($device->isSellable());
        $this->assertSame(TransferStatus::EnTransit, $transfer->status);
        $this->assertSame(DeviceStatus::PretAVendre, $transfer->items()->sole()->previous_status);

        $movement = StockMovement::withoutGlobalScopes()->where('item_type', 'device')->sole();
        $this->assertSame(MovementType::TransfertSortie, $movement->type);
        $this->assertSame(-1, $movement->quantity);
        $this->assertSame($this->a->id, $movement->shop_id);
        $this->assertTrue($movement->document->is($transfer));
    }

    public function test_envoi_retire_la_quantite_d_accessoire(): void
    {
        $product = $this->productIn($this->a, $this->chargeur);

        $transfer = $this->send([], [['product_id' => $product->id, 'quantity' => 3]]);

        $this->assertSame(7, $product->fresh()->quantity);
        $item = $transfer->items()->sole();
        $this->assertSame(3, $item->quantity_sent);
        $this->assertSame(1500, $item->unit_cost);
        $movement = StockMovement::withoutGlobalScopes()->where('type', MovementType::TransfertSortie)->sole();
        $this->assertSame(-3, $movement->quantity);
        $this->assertSame(1500, $movement->unit_cost);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_jeton_deja_utilise_renvoie_le_meme_transfert(): void
    {
        $product = $this->productIn($this->a, $this->chargeur);
        $key = (string) Str::uuid();

        $first = $this->send([], [['product_id' => $product->id, 'quantity' => 3]], key: $key);
        $second = $this->send([], [['product_id' => $product->id, 'quantity' => 3]], key: $key);

        $this->assertTrue($first->is($second));
        $this->assertSame(1, StockTransfer::withoutGlobalScopes()->count());
        $this->assertSame(7, $product->fresh()->quantity);
    }

    public function test_un_appareil_en_transit_ne_peut_pas_repartir(): void
    {
        $device = $this->deviceIn($this->a);
        $this->send([$device->imei]);

        $this->expectRule('imeis.0', fn () => $this->send([$device->imei], to: $this->c));
    }

    public function test_un_appareil_vendu_ou_perdu_est_refuse(): void
    {
        $sold = $this->deviceIn($this->a, ['status' => DeviceStatus::Vendu]);
        $lost = $this->deviceIn($this->a, ['status' => DeviceStatus::Perdu]);

        $this->expectRule('imeis.0', fn () => $this->send([$sold->imei]));
        $this->expectRule('imeis.0', fn () => $this->send([$lost->imei]));
    }

    public function test_imei_d_une_autre_boutique_est_refuse_sans_la_nommer(): void
    {
        $elsewhere = $this->deviceIn($this->c);

        $this->expectRule('imeis.0', fn () => $this->send([$elsewhere->imei]), 'Gamma');
        $this->assertSame(DeviceStatus::EnStock, $elsewhere->fresh()->status);
    }

    public function test_imei_avec_espaces_est_normalise(): void
    {
        $device = $this->deviceIn($this->a, ['imei' => '490154203237518']);

        $this->send(['490 154 203 237 518']);

        $this->assertSame(DeviceStatus::EnTransit, $device->fresh()->status);
    }

    public function test_meme_imei_deux_fois_refuse(): void
    {
        $device = $this->deviceIn($this->a);

        $this->expectRule('imeis.1', fn () => $this->send([$device->imei, $device->imei]));
    }

    public function test_quantite_superieure_au_stock_refusee(): void
    {
        $product = $this->productIn($this->a, $this->chargeur, 2);

        $this->expectRule('accessories.0.quantity', fn () => $this->send([], [['product_id' => $product->id, 'quantity' => 3]]));
        $this->assertSame(2, $product->fresh()->quantity);
    }

    public function test_ligne_d_accessoire_d_une_autre_boutique_refusee(): void
    {
        $product = $this->productIn($this->c, $this->chargeur);

        $this->expectRule('accessories.0.product_id', fn () => $this->send([], [['product_id' => $product->id, 'quantity' => 1]]));
    }

    public function test_destination_identique_ou_archivee_refusee(): void
    {
        $device = $this->deviceIn($this->a);
        $this->expectRule('to_shop_id', fn () => $this->send([$device->imei], to: $this->a));

        $this->c->update(['is_active' => false]);
        $this->expectRule('to_shop_id', fn () => $this->send([$device->imei], to: $this->c));
    }

    public function test_transfert_vide_refuse(): void
    {
        $this->expectRule('imeis', fn () => $this->send());
    }

    public function test_refus_si_inventaire_ouvert_a_l_envoi_ou_a_la_destination(): void
    {
        $device = $this->deviceIn($this->a);

        $inventory = Inventory::factory()->create(['shop_id' => $this->b->id]);
        $this->expectRule('shop', fn () => $this->send([$device->imei]), 'Beta');

        $inventory->update(['status' => 'valide']);
        Inventory::factory()->create(['shop_id' => $this->a->id]);
        $this->expectRule('shop', fn () => $this->send([$device->imei]));
        $this->assertSame(DeviceStatus::EnStock, $device->fresh()->status);
    }

    public function test_arrivage_refuse_si_inventaire_ouvert(): void
    {
        Inventory::factory()->create(['shop_id' => $this->a->id]);
        $this->actAs($this->patron);

        $this->expectRule('shop', fn () => app(RecordPurchase::class)->handle($this->patron, [
            'shop_id' => $this->a->id, 'supplier_id' => Supplier::factory()->create()->id, 'invoice_number' => null,
            'purchased_on' => '2026-12-19', 'idempotency_key' => (string) Str::uuid(),
            'devices' => [['phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => '490154203237518',
                'condition' => 'occasion', 'acquisition_cost' => 50000]],
        ]));
    }

    public function test_numero_suit_le_prefixe_de_la_boutique(): void
    {
        $first = $this->send([$this->deviceIn($this->a)->imei]);
        $second = $this->send([$this->deviceIn($this->a)->imei], actor: $this->patron);

        $this->assertSame('ABG-T0001', $first->number);
        $this->assertSame('ABG-T0002', $second->number);
    }

    public function test_annulation_rend_statut_et_quantites(): void
    {
        $device = $this->deviceIn($this->a, ['status' => DeviceStatus::AReparer]);
        $product = $this->productIn($this->a, $this->chargeur);
        $transfer = $this->send([$device->imei], [['product_id' => $product->id, 'quantity' => 3]]);

        app(CancelTransfer::class)->handle($this->gerantA, $transfer, 'Erreur de boutique');

        $this->assertSame(DeviceStatus::AReparer, $device->fresh()->status);
        $this->assertSame(10, $product->fresh()->quantity);
        $transfer->refresh();
        $this->assertSame(TransferStatus::Annule, $transfer->status);
        $this->assertSame($this->gerantA->id, $transfer->cancelled_by);
        $this->assertNotNull($transfer->cancelled_at);
        $this->assertSame(2, StockMovement::withoutGlobalScopes()->where('type', MovementType::TransfertRetour)->count());
        $this->assertQuantitiesMatchMovements();
    }

    public function test_annulation_impossible_apres_reception(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $transfer->update(['status' => TransferStatus::Recu]);

        $this->expectRule('transfer', fn () => app(CancelTransfer::class)->handle($this->gerantA, $transfer, null));
    }

    public function test_le_destinataire_ne_peut_pas_annuler(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $this->actAs($this->gerantB);

        $this->expectRule('transfer', fn () => app(CancelTransfer::class)->handle($this->gerantB, $transfer, null));
    }

    public function test_journal_envoi_et_annulation(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        app(CancelTransfer::class)->handle($this->gerantA, $transfer, null);

        $logs = Activity::withoutGlobalScopes()->where('log_name', 'transfert')->get();
        $this->assertCount(2, $logs);
        $this->assertTrue($logs->every(fn ($log) => $log->shop_id === $this->a->id));
    }
}
