<?php

namespace Tests\Feature;

use App\Actions\Stock\CancelTransfer;
use App\Actions\Stock\ReceiveTransfer;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTransfers;
use Tests\TestCase;

class ReceiveTransferTest extends TestCase
{
    use BuildsTransfers, RefreshDatabase;

    private Accessory $chargeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShops();
        $this->chargeur = Accessory::factory()->create(['name' => 'Chargeur USB-C']);
    }

    private function receive(StockTransfer $transfer, array $data = [], ?User $actor = null): StockTransfer
    {
        $actor ??= $this->gerantB;
        $this->actAs($actor);

        return app(ReceiveTransfer::class)->handle($actor, $transfer, $data + ['missing_item_ids' => [], 'received' => [], 'extra_imeis' => []]);
    }

    private function itemFor(StockTransfer $transfer, string $type): int
    {
        return $transfer->items()->where('item_type', $type)->value('id');
    }

    public function test_l_appareil_change_de_boutique_et_garde_son_prix(): void
    {
        $device = $this->deviceIn($this->a, ['status' => DeviceStatus::PretAVendre, 'acquisition_cost' => 90000, 'repair_cost' => 5000]);
        $transfer = $this->send([$device->imei]);

        $result = $this->receive($transfer);

        $device = Device::withoutGlobalScopes()->find($device->id);
        $this->assertSame($this->b->id, $device->shop_id);
        $this->assertSame(DeviceStatus::PretAVendre, $device->status);
        $this->assertSame(120000, $device->sale_price);
        $this->assertSame(90000, $device->acquisition_cost);
        $this->assertSame(5000, $device->repair_cost);
        $this->assertSame(TransferStatus::Recu, $result->status);
        $this->assertSame($this->gerantB->id, $result->received_by);
        $this->assertSame(1, $result->items()->sole()->quantity_received);

        $entry = StockMovement::withoutGlobalScopes()->where('type', MovementType::TransfertEntree)->sole();
        $this->assertSame($this->b->id, $entry->shop_id);
        $this->assertSame(1, $entry->quantity);
    }

    public function test_accessoire_recu_complete_la_ligne_existante(): void
    {
        $sent = $this->productIn($this->a, $this->chargeur, 10, 1500, 3000);
        $mine = $this->productIn($this->b, $this->chargeur, 10, 1800, 3500);
        $transfer = $this->send([], [['product_id' => $sent->id, 'quantity' => 10]]);

        $this->receive($transfer, ['received' => [$this->itemFor($transfer, 'product') => 10]]);

        $mine = Product::withoutGlobalScopes()->find($mine->id);
        $this->assertSame(20, $mine->quantity);
        $this->assertSame(1650, $mine->average_cost);
        $this->assertSame(3500, $mine->sale_price);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_accessoire_recu_cree_la_ligne_avec_le_prix_de_l_envoi(): void
    {
        $sent = $this->productIn($this->a, $this->chargeur, 10, 1500, 3000);
        $transfer = $this->send([], [['product_id' => $sent->id, 'quantity' => 4]]);

        $this->receive($transfer, ['received' => [$this->itemFor($transfer, 'product') => 4]]);

        $created = Product::withoutGlobalScopes()->where('shop_id', $this->b->id)->sole();
        $this->assertSame($this->chargeur->id, $created->accessory_id);
        $this->assertSame(4, $created->quantity);
        $this->assertSame(1500, $created->average_cost);
        $this->assertSame(3000, $created->sale_price);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_appareil_manquant_laisse_le_transfert_a_regler(): void
    {
        $device = $this->deviceIn($this->a);
        $transfer = $this->send([$device->imei]);

        $result = $this->receive($transfer, ['missing_item_ids' => [$this->itemFor($transfer, 'device')]]);

        $device = Device::withoutGlobalScopes()->find($device->id);
        $this->assertSame(DeviceStatus::EnTransit, $device->status);
        $this->assertSame($this->a->id, $device->shop_id);
        $this->assertSame(TransferStatus::ARegler, $result->status);
        $this->assertSame(0, $result->items()->sole()->quantity_received);
    }

    public function test_accessoires_en_trop_entrent_chez_le_destinataire(): void
    {
        $sent = $this->productIn($this->a, $this->chargeur);
        $transfer = $this->send([], [['product_id' => $sent->id, 'quantity' => 3]]);

        $result = $this->receive($transfer, ['received' => [$this->itemFor($transfer, 'product') => 5]]);

        $this->assertSame(5, Product::withoutGlobalScopes()->where('shop_id', $this->b->id)->value('quantity'));
        $this->assertSame(TransferStatus::ARegler, $result->status);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_quantite_recue_absente_vaut_la_quantite_envoyee(): void
    {
        $sent = $this->productIn($this->a, $this->chargeur);
        $transfer = $this->send([], [['product_id' => $sent->id, 'quantity' => 3]]);

        $result = $this->receive($transfer);

        $this->assertSame(TransferStatus::Recu, $result->status);
        $this->assertSame(3, Product::withoutGlobalScopes()->where('shop_id', $this->b->id)->value('quantity'));
    }

    public function test_imei_en_trop_enregistre_sans_effet_sur_le_stock(): void
    {
        $device = $this->deviceIn($this->a);
        $other = $this->deviceIn($this->c, ['imei' => '490154203237518']);
        $transfer = $this->send([$device->imei]);

        $result = $this->receive($transfer, ['extra_imeis' => ['490 154 203 237 518']]);

        $this->assertSame(['490154203237518'], $result->extras()->pluck('imei')->all());
        $this->assertSame($this->c->id, Device::withoutGlobalScopes()->find($other->id)->shop_id);
        $this->assertSame(TransferStatus::ARegler, $result->status);
    }

    public function test_une_reception_deja_faite_est_refusee(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $this->receive($transfer);

        $this->expectException(StockRuleViolation::class);
        $this->receive($transfer);
    }

    public function test_un_transfert_annule_ne_se_recoit_pas(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        app(CancelTransfer::class)->handle($this->gerantA, $transfer, null);

        $this->expectException(StockRuleViolation::class);
        $this->receive($transfer);
    }

    public function test_le_gerant_de_l_envoi_ne_peut_pas_recevoir(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);

        $this->expectException(AuthorizationException::class);
        $this->receive($transfer, actor: $this->gerantA);
    }

    public function test_le_patron_peut_recevoir(): void
    {
        $device = $this->deviceIn($this->a);
        $transfer = $this->send([$device->imei]);

        $this->receive($transfer, actor: $this->patron);

        $this->assertSame($this->b->id, Device::withoutGlobalScopes()->find($device->id)->shop_id);
    }

    public function test_refus_si_inventaire_ouvert_a_la_destination(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $this->actAs($this->patron);
        Inventory::factory()->create(['shop_id' => $this->b->id]);

        $this->expectException(StockRuleViolation::class);
        $this->receive($transfer);
    }

    public function test_quantite_egale_somme_des_mouvements(): void
    {
        $sent = $this->productIn($this->a, $this->chargeur, 10);
        $this->productIn($this->b, $this->chargeur, 2, 2000);
        $transfer = $this->send([$this->deviceIn($this->a)->imei], [['product_id' => $sent->id, 'quantity' => 6]]);

        $this->receive($transfer, ['received' => [$this->itemFor($transfer, 'product') => 4]]);

        $this->assertQuantitiesMatchMovements();
    }
}
