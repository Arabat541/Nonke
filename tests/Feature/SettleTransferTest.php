<?php

namespace Tests\Feature;

use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\SettleTransfer;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTransfers;
use Tests\TestCase;

class SettleTransferTest extends TestCase
{
    use BuildsTransfers, RefreshDatabase;

    private Accessory $chargeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShops();
        $this->chargeur = Accessory::factory()->create(['name' => 'Chargeur USB-C']);
    }

    /** Transfert A → B : un appareil manquant et/ou des accessoires reçus en quantité différente. */
    private function withDiscrepancy(?Device $missingDevice = null, ?Product $product = null, int $sent = 0, int $received = 0): StockTransfer
    {
        $transfer = $this->send(
            $missingDevice ? [$missingDevice->imei] : [],
            $product ? [['product_id' => $product->id, 'quantity' => $sent]] : [],
        );
        $this->actAs($this->gerantB);
        $items = $transfer->items;

        return app(ReceiveTransfer::class)->handle($this->gerantB, $transfer, [
            'missing_item_ids' => $items->where('item_type', 'device')->pluck('id')->all(),
            'received' => $items->where('item_type', 'product')->mapWithKeys(fn ($i) => [$i->id => $received])->all(),
            'extra_imeis' => [],
        ]);
    }

    private function settle(StockTransfer $transfer, array $byType, string $note = 'Colis contrôlé avec le livreur'): void
    {
        $this->actAs($this->patron);
        $resolutions = $transfer->items()->get()->mapWithKeys(fn ($item) => [$item->id => $byType[$item->item_type]])->all();
        app(SettleTransfer::class)->handle($this->patron, $transfer, $resolutions, $note);
    }

    private function expectRule(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Une règle de stock aurait dû refuser.');
        } catch (StockRuleViolation) {
            $this->assertTrue(true);
        }
    }

    public function test_appareil_manquant_declare_perdu(): void
    {
        $device = $this->deviceIn($this->a);
        $transfer = $this->withDiscrepancy($device);

        $this->settle($transfer, ['device' => 'perdu']);

        $device = Device::withoutGlobalScopes()->find($device->id);
        $this->assertSame(DeviceStatus::Perdu, $device->status);
        $this->assertSame($this->a->id, $device->shop_id);
        $loss = StockMovement::withoutGlobalScopes()->where('type', MovementType::Perte)->sole();
        $this->assertSame(0, $loss->quantity);
        $this->assertStringContainsString('Colis contrôlé', $loss->reason);
        $transfer->refresh();
        $this->assertSame(TransferStatus::Regle, $transfer->status);
        $this->assertSame('perdu', $transfer->items()->sole()->resolution);
        $this->assertSame($this->patron->id, $transfer->settled_by);
        $this->assertSame('Colis contrôlé avec le livreur', $transfer->settlement_note);
    }

    public function test_appareil_manquant_rendu_a_l_envoi(): void
    {
        $device = $this->deviceIn($this->a, ['status' => DeviceStatus::AReparer]);
        $transfer = $this->withDiscrepancy($device);

        $this->settle($transfer, ['device' => 'retour']);

        $this->assertSame(DeviceStatus::AReparer, Device::withoutGlobalScopes()->find($device->id)->status);
        $back = StockMovement::withoutGlobalScopes()->where('type', MovementType::TransfertRetour)->sole();
        $this->assertSame($this->a->id, $back->shop_id);
        $this->assertSame(1, $back->quantity);
    }

    public function test_accessoires_manquants_perdus(): void
    {
        $product = $this->productIn($this->a, $this->chargeur);
        $transfer = $this->withDiscrepancy(product: $product, sent: 5, received: 3);

        $this->settle($transfer, ['product' => 'perdu']);

        $this->assertSame(5, Product::withoutGlobalScopes()->find($product->id)->quantity);
        $loss = StockMovement::withoutGlobalScopes()->where('type', MovementType::Perte)->sole();
        $this->assertSame(0, $loss->quantity);
        $this->assertStringContainsString('2 pièces', $loss->reason);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_accessoires_manquants_rendus(): void
    {
        $product = $this->productIn($this->a, $this->chargeur);
        $transfer = $this->withDiscrepancy(product: $product, sent: 5, received: 3);

        $this->settle($transfer, ['product' => 'retour']);

        $this->assertSame(7, Product::withoutGlobalScopes()->find($product->id)->quantity);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_accessoires_en_trop_retires_de_l_envoi(): void
    {
        $product = $this->productIn($this->a, $this->chargeur);
        $transfer = $this->withDiscrepancy(product: $product, sent: 3, received: 5);

        $this->settle($transfer, ['product' => 'retire_envoi']);

        $this->assertSame(5, Product::withoutGlobalScopes()->find($product->id)->quantity);
        $adjust = StockMovement::withoutGlobalScopes()->where('type', MovementType::Ajustement)->sole();
        $this->assertSame(-2, $adjust->quantity);
        $this->assertSame($this->a->id, $adjust->shop_id);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_accessoires_en_trop_gardes(): void
    {
        $product = $this->productIn($this->a, $this->chargeur);
        $transfer = $this->withDiscrepancy(product: $product, sent: 3, received: 5);

        $this->settle($transfer, ['product' => 'garde']);

        $this->assertSame(7, Product::withoutGlobalScopes()->find($product->id)->quantity);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_retrait_refuse_si_l_envoi_n_en_a_plus_assez(): void
    {
        $product = $this->productIn($this->a, $this->chargeur, 3);
        $transfer = $this->withDiscrepancy(product: $product, sent: 3, received: 5);

        $this->expectRule(fn () => $this->settle($transfer, ['product' => 'retire_envoi']));
        $this->assertSame(TransferStatus::ARegler, $transfer->fresh()->status);
    }

    public function test_note_obligatoire(): void
    {
        $transfer = $this->withDiscrepancy($this->deviceIn($this->a));

        $this->expectRule(fn () => $this->settle($transfer, ['device' => 'perdu'], '  '));
    }

    public function test_resolution_manquante_refusee(): void
    {
        $transfer = $this->withDiscrepancy($this->deviceIn($this->a));
        $this->actAs($this->patron);

        $this->expectRule(fn () => app(SettleTransfer::class)->handle($this->patron, $transfer, [], 'note'));
    }

    public function test_resolution_inadaptee_refusee(): void
    {
        $transfer = $this->withDiscrepancy($this->deviceIn($this->a));

        $this->expectRule(fn () => $this->settle($transfer, ['device' => 'garde']));
    }

    public function test_un_transfert_recu_sans_ecart_ne_se_regle_pas(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);

        $this->expectRule(fn () => $this->settle($transfer, ['device' => 'perdu']));
    }

    public function test_reserve_au_patron(): void
    {
        $transfer = $this->withDiscrepancy($this->deviceIn($this->a));
        $resolutions = [$transfer->items()->value('id') => 'perdu'];

        $this->expectException(AuthorizationException::class);
        app(SettleTransfer::class)->handle($this->gerantB, $transfer, $resolutions, 'note');
    }

    public function test_reglement_refuse_si_inventaire_ouvert(): void
    {
        $transfer = $this->withDiscrepancy($this->deviceIn($this->a));
        $this->actAs($this->patron);
        Inventory::factory()->create(['shop_id' => $this->a->id]);

        $this->expectRule(fn () => $this->settle($transfer, ['device' => 'retour']));
        $this->assertSame(TransferStatus::ARegler, $transfer->fresh()->status);
    }

    public function test_journal_reglement_avec_la_note(): void
    {
        $transfer = $this->withDiscrepancy($this->deviceIn($this->a));

        $this->settle($transfer, ['device' => 'perdu']);

        $log = Activity::withoutGlobalScopes()->where('log_name', 'transfert')->where('description', 'Transfert réglé')->sole();
        $this->assertSame($this->a->id, $log->shop_id);
        $this->assertSame('Colis contrôlé avec le livreur', $log->properties['note']);
    }
}
