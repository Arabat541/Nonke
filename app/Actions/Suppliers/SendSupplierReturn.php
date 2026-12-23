<?php

namespace App\Actions\Suppliers;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Actions\Suppliers\Concerns\LocksSupplier;
use App\Actions\Suppliers\Concerns\LogsSupplier;
use App\Actions\Suppliers\Concerns\WritesReturnStock;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\SupplierReturnOutcome;
use App\Enums\SupplierReturnStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Support\Imei;
use App\Support\InventoryGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

/**
 * Renvoie des articles à un fournisseur : les appareils passent « chez le fournisseur », les accessoires sortent du stock.
 * N'écrit rien dans le compte du fournisseur : c'est sa réponse qui compte. Un jeton déjà utilisé renvoie le retour existant.
 */
class SendSupplierReturn
{
    use ChecksCashEntry, LocksShop, LocksSupplier, LogsSupplier, WritesReturnStock;

    /** Statuts qu'un appareil peut avoir pour être renvoyé. */
    public const RETURNABLE = [DeviceStatus::EnStock, DeviceStatus::PretAVendre, DeviceStatus::AReparer];

    public static function allowed(User $actor, ?int $shopId = null): bool
    {
        return $actor->can('fournisseurs.retourner') && ($shopId === null || self::reachesShop($actor, $shopId));
    }

    /**
     * @param  array{shop_id: int, supplier_id: int, reason: string, idempotency_key: string, imeis?: list<string>,
     *     accessories?: list<array{purchase_id: int, product_id: int, quantity: int}>}  $data
     */
    public function handle(User $actor, array $data): SupplierReturn
    {
        $shopId = (int) $data['shop_id'];
        if (! self::allowed($actor, $shopId)) {
            throw new AuthorizationException;
        }

        $reason = $this->requiredReason($data['reason']);
        $imeis = $this->checkImeis($data['imeis'] ?? []);
        // Clés gardées : un refus désigne la ligne saisie.
        $accessories = array_filter($data['accessories'] ?? [], fn (array $line) => (int) $line['quantity'] > 0);
        if ($imeis === [] && $accessories === []) {
            throw new StockRuleViolation(['imeis' => 'Ajoutez au moins un appareil ou un accessoire.']);
        }

        // Lues ici pour savoir quoi verrouiller ; tout est relu sous les verrous.
        $devicePurchases = Device::withoutGlobalScope('shop')->where('shop_id', $shopId)->whereIn('imei', $imeis)
            ->whereNotNull('purchase_id')->pluck('purchase_id')->all();

        return $this->onceInShopTransaction(
            $this->shopsToLock($shopId, $devicePurchases),
            $data['idempotency_key'],
            fn (string $key) => $this->existing($actor, $key),
            function () use ($actor, $data, $shopId, $reason, $imeis, $accessories, $devicePurchases) {
                InventoryGuard::ensureNoOpenInventory($shopId);
                $supplier = $this->activeSupplier((int) $data['supplier_id']);

                $return = SupplierReturn::create([
                    'shop_id' => $shopId,
                    'supplier_id' => $supplier->id,
                    'number' => $this->nextNumber(Shop::findOrFail($shopId)),
                    'status' => SupplierReturnStatus::Envoye,
                    'reason' => $reason,
                    'sent_by' => $actor->id,
                    'sent_at' => now(),
                    'idempotency_key' => $data['idempotency_key'],
                ]);

                $purchases = Purchase::withoutGlobalScope('shop')->whereKey([...$devicePurchases, ...array_column($accessories, 'purchase_id')])
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                $devices = [];
                foreach ($imeis as $index => $imei) {
                    $devices[] = $this->sendDevice($actor, $return, $purchases, $index, $imei);
                }
                $products = [];
                foreach ($accessories as $index => $line) {
                    $products[] = $this->sendProduct($actor, $return, $purchases, $index, $line);
                }

                $this->logSupplier($actor, $return, 'Retour envoyé', [
                    'supplier' => $supplier->name, 'number' => $return->number, 'reason' => $reason,
                    'devices' => $devices, 'accessories' => $products,
                ]);

                return $return;
            },
        );
    }

    /**
     * Quantité de cet accessoire qu'on peut encore renvoyer sur cette facture : pas plus que le stock, ni que l'acheté
     * moins ce qui attend une réponse, a donné un avoir ou a été jeté.
     */
    public static function returnable(Purchase $purchase, Product $product): int
    {
        $bought = (int) self::purchaseMovements($purchase, $product)->sum('quantity');
        $gone = (int) SupplierReturnLine::where('purchase_id', $purchase->id)
            ->where('item_type', $product->getMorphClass())->where('item_id', $product->id)
            ->whereHas('supplierReturn', fn ($q) => $q->withoutGlobalScope('shop')->where('status', '!=', SupplierReturnStatus::Annule))
            ->where(fn ($q) => $q->whereNull('outcome')->orWhere('outcome', SupplierReturnOutcome::Avoir)->orWhere('scrapped', true))
            ->sum('quantity');

        return max(0, min($product->quantity, $bought - $gone));
    }

    /**
     * Articles renvoyés sans garantie, ou après sa fin (le dernier jour compte) : à signaler, sans bloquer.
     *
     * @return list<string>
     */
    public static function warnings(SupplierReturn $return): array
    {
        $lines = $return->lines()->orderBy('id')->with([
            'item' => fn (MorphTo $morph) => $morph->morphWith([Product::class => ['accessory']]),
            'purchase' => fn ($q) => $q->withoutGlobalScope('shop'),
        ])->get();

        return $lines->map(function (SupplierReturnLine $line) use ($return) {
            $end = $line->purchase->warrantyEndsOn();
            $name = $line->isDevice() ? $line->item->imei : $line->item->accessory->name;

            return match (true) {
                $end === null => "{$name} : sans garantie fournisseur",
                $return->sent_at->copy()->startOfDay()->gt($end) => "{$name} : hors garantie depuis le ".$end->format('d/m/Y'),
                default => null,
            };
        })->filter()->values()->all();
    }

    /** Un jeton d'une autre boutique est refusé : il ne donne jamais son retour. */
    private function existing(User $actor, string $key): ?SupplierReturn
    {
        $return = SupplierReturn::withoutGlobalScopes()->where('idempotency_key', $key)->first();
        if ($return && ! self::allowed($actor, $return->shop_id)) {
            throw new AuthorizationException;
        }

        return $return;
    }

    /** @return array<int, string> */
    private function checkImeis(array $imeis): array
    {
        $seen = [];
        foreach ($imeis as $index => $raw) {
            $imei = Imei::normalize((string) $raw);
            if (! Imei::isWellFormed($imei)) {
                throw new StockRuleViolation(["imeis.$index" => "L'IMEI doit compter 15 chiffres."]);
            }
            if (in_array($imei, $seen, true)) {
                throw new StockRuleViolation(["imeis.$index" => 'Cet IMEI est saisi deux fois.']);
            }
            $seen[$index] = $imei;
        }

        return $seen;
    }

    /**
     * @param  Collection<int, Purchase>  $purchases
     * @return array{imei: string, status_before: string, status_after: string}
     */
    private function sendDevice(User $actor, SupplierReturn $return, Collection $purchases, int $index, string $imei): array
    {
        $refuse = fn (string $message) => throw new StockRuleViolation(["imeis.$index" => $message]);

        $device = Device::withoutGlobalScope('shop')
            ->where('shop_id', $return->shop_id)->where('imei', $imei)->lockForUpdate()->first();
        if (! $device) {
            $refuse('IMEI introuvable dans le stock de cette boutique.');
        }
        if (! in_array($device->status, self::RETURNABLE, true)) {
            $refuse('Cet appareil est « '.$device->status->label().' » : il ne peut pas être renvoyé.');
        }
        if ($device->origin !== DeviceOrigin::Achat || $device->purchase_id === null) {
            $refuse("Cet appareil n'a pas été acheté à un fournisseur.");
        }

        $purchase = $purchases[$device->purchase_id] ?? $refuse("Cet appareil vient de changer d'état. Recommencez.");
        // Le compte est celui de la boutique qui a acheté : jamais nommée à un gérant.
        if ($purchase->shop_id !== $return->shop_id && ! $actor->isPatron()) {
            $refuse('Cet appareil doit être renvoyé par le patron.');
        }
        if ($purchase->supplier_id !== $return->supplier_id) {
            $refuse("Cet appareil n'a pas été acheté chez ce fournisseur.");
        }

        $previous = $device->status;
        $device->status = DeviceStatus::RetourFournisseur;
        $device->save();

        $line = $return->lines()->create([
            'purchase_id' => $purchase->id,
            'item_type' => $device->getMorphClass(),
            'item_id' => $device->id,
            'quantity' => 1,
            'unit_cost' => $device->acquisition_cost,
            'stock_cost' => $device->costPrice(),
            'previous_status' => $previous,
        ]);
        $this->returnMovement($actor, $return, $line, MovementType::RetourFournisseur, -1, $return->reason);

        return ['imei' => $imei, 'status_before' => $previous->value, 'status_after' => $device->status->value];
    }

    /**
     * @param  Collection<int, Purchase>  $purchases
     * @param  array{purchase_id: int, product_id: int, quantity: int}  $input
     * @return array{accessory: string, quantity: int, stock_before: int, stock_after: int}
     */
    private function sendProduct(User $actor, SupplierReturn $return, Collection $purchases, int $index, array $input): array
    {
        $refuse = fn (string $field, string $message) => throw new StockRuleViolation(["accessories.$index.$field" => $message]);
        $quantity = (int) $input['quantity'];

        // Même boutique seulement : un accessoire transféré ne garde pas sa facture.
        $purchase = $purchases[(int) $input['purchase_id']] ?? null;
        if ($purchase?->shop_id !== $return->shop_id) {
            $refuse('purchase_id', 'Facture introuvable dans cette boutique.');
        }
        if ($purchase->supplier_id !== $return->supplier_id) {
            $refuse('purchase_id', "Cette facture n'est pas de ce fournisseur.");
        }

        $product = Product::withoutGlobalScope('shop')
            ->where('shop_id', $return->shop_id)->whereKey($input['product_id'])->lockForUpdate()->first();
        if (! $product) {
            $refuse('product_id', 'Accessoire introuvable dans le stock de cette boutique.');
        }
        if ($quantity > $product->quantity) {
            $refuse('quantity', "Il n'en reste que {$product->quantity} en stock.");
        }
        $returnable = self::returnable($purchase, $product);
        if ($quantity > $returnable) {
            $refuse('quantity', $returnable === 0
                ? "Il n'y a plus rien à renvoyer sur cette facture pour cet accessoire."
                : "Sur cette facture, il n'en reste que {$returnable} à renvoyer.");
        }

        $before = $product->quantity;
        $product->quantity -= $quantity;
        $product->save();

        $line = $return->lines()->create([
            'purchase_id' => $purchase->id,
            'item_type' => $product->getMorphClass(),
            'item_id' => $product->id,
            'quantity' => $quantity,
            // Une facture porte chaque accessoire une seule fois (PurchaseRequest).
            'unit_cost' => (int) self::purchaseMovements($purchase, $product)->value('unit_cost'),
            'stock_cost' => $product->average_cost,
        ]);
        $this->returnMovement($actor, $return, $line, MovementType::RetourFournisseur, -$quantity, $return->reason);

        return ['accessory' => $product->accessory->name, 'quantity' => $quantity, 'stock_before' => $before, 'stock_after' => $product->quantity];
    }

    /** @return Builder<StockMovement> entrées de cet accessoire par cette facture */
    private static function purchaseMovements(Purchase $purchase, Product $product): Builder
    {
        return StockMovement::withoutGlobalScope('shop')->where('type', MovementType::Achat)
            ->where('document_type', $purchase->getMorphClass())->where('document_id', $purchase->id)
            ->where('item_type', $product->getMorphClass())->where('item_id', $product->id);
    }

    /** Suite du plus grand numéro de retour de la boutique (appelé sous le verrou de la boutique). */
    private function nextNumber(Shop $shop): string
    {
        $max = (int) SupplierReturn::withoutGlobalScopes()->where('shop_id', $shop->id)
            ->max(DB::raw("CAST(SUBSTRING_INDEX(number, '-R', -1) AS UNSIGNED)"));

        return sprintf('%s-R%04d', $shop->receipt_prefix, $max + 1);
    }
}
