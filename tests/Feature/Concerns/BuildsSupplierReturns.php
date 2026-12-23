<?php

namespace Tests\Feature\Concerns;

use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\SendTransfer;
use App\Actions\Suppliers\CancelSupplierReturn;
use App\Actions\Suppliers\SendSupplierReturn;
use App\Enums\InventoryStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use Illuminate\Support\Str;

/** Articles achetés chez un grossiste, puis renvoyés ; refus vérifiés sans aucune écriture. */
trait BuildsSupplierReturns
{
    use BuildsSuppliers;

    protected Supplier $grossiste;

    protected function setUpSupplierReturns(): void
    {
        $this->setUpSales();
        $this->grossiste = $this->supplier(['name' => 'Grossiste Adjamé']);
    }

    /** Retour de la boutique de l'acteur (A pour le patron), par le gérant de A sauf indication contraire. */
    protected function sendBack(array $imeis = [], array $accessories = [], ?User $actor = null, array $overrides = []): SupplierReturn
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(SendSupplierReturn::class)->handle($actor, $overrides + [
            'shop_id' => $actor->shop_id ?? $this->a->id,
            'supplier_id' => $this->grossiste->id,
            'reason' => 'Écran défectueux',
            'idempotency_key' => (string) Str::uuid(),
            'imeis' => $imeis,
            'accessories' => $accessories,
        ]);
    }

    protected function cancel(SupplierReturn $return, ?User $actor = null): SupplierReturn
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(CancelSupplierReturn::class)->handle($actor, $return);
    }

    /** Appareil acheté chez le grossiste par la boutique A. */
    protected function boughtDevice(array $attributes = [], array $purchase = [], int $cost = 95000): Device
    {
        $purchase = $this->purchaseOf($this->grossiste, $cost, $purchase);
        $device = Device::withoutGlobalScopes()->where('purchase_id', $purchase->id)->sole();
        $device->update($attributes);

        return $device;
    }

    /** @return array{0: Purchase, 1: Product} */
    protected function boughtAccessory(Accessory $accessory, int $quantity, int $cost, array $overrides = []): array
    {
        $purchase = $this->purchaseOf($this->grossiste, 0, $overrides + [
            'devices' => [], 'accessories' => [['accessory_id' => $accessory->id, 'quantity' => $quantity, 'unit_cost' => $cost, 'sale_price' => 3000]],
        ]);

        return [$purchase, Product::withoutGlobalScopes()->where('shop_id', $purchase->shop_id)->where('accessory_id', $accessory->id)->sole()];
    }

    protected function transferToB(string $imei): void
    {
        $this->actAs($this->patron);
        $transfer = app(SendTransfer::class)->handle($this->patron, [
            'from_shop_id' => $this->a->id, 'to_shop_id' => $this->b->id,
            'idempotency_key' => (string) Str::uuid(), 'imeis' => [$imei],
        ]);
        app(ReceiveTransfer::class)->handle($this->patron, $transfer, []);
    }

    protected function openInventory(Shop $shop): Inventory
    {
        $this->actAs($this->patron);

        return Inventory::create(['shop_id' => $shop->id, 'status' => InventoryStatus::Ouvert, 'opened_by' => $this->patron->id]);
    }

    /** Le refus porte sur ce champ, et rien n'est écrit. Renvoie le message. */
    protected function assertRefused(string $field, callable $fn): string
    {
        $written = fn () => [
            SupplierReturn::withoutGlobalScopes()->orderBy('id')->get()->toArray(), SupplierReturnLine::orderBy('id')->get()->toArray(),
            Device::withoutGlobalScopes()->orderBy('id')->get()->toArray(), Product::withoutGlobalScopes()->orderBy('id')->get()->toArray(),
            StockMovement::withoutGlobalScopes()->count(), SupplierLedgerEntry::withoutGlobalScopes()->count(),
        ];
        $before = $written();

        try {
            $fn();
        } catch (StockRuleViolation $e) {
            $this->assertSame([$field], array_keys($e->errors), json_encode($e->errors));
            $this->assertSame($before, $written());

            return $e->errors[$field];
        }

        $this->fail('Une règle aurait dû refuser.');
    }
}
