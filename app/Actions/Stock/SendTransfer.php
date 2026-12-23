<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\WritesTransferStock;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\Imei;
use App\Support\InventoryGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Crée et envoie un transfert en une fois : les appareils passent « en transit » (ils restent dans la boutique
 * d'envoi jusqu'à la réception), les quantités d'accessoires sortent du stock d'envoi. Une transaction ;
 * un jeton déjà utilisé renvoie le transfert existant sans rien écrire.
 */
class SendTransfer
{
    use WritesTransferStock;

    /** Statuts qu'un appareil peut avoir pour partir. */
    public const SENDABLE = [DeviceStatus::EnStock, DeviceStatus::AReparer, DeviceStatus::PretAVendre];

    public static function allowed(User $actor, int $fromShopId): bool
    {
        return $actor->isPatron() || ($actor->shop_id === $fromShopId && $actor->can('transferts.valider'));
    }

    /**
     * @param  array{from_shop_id: int, to_shop_id: int, idempotency_key: string, note?: ?string,
     *     imeis?: list<string>, accessories?: list<array{product_id: int, quantity: int}>}  $data
     */
    public function handle(User $actor, array $data): StockTransfer
    {
        if ($existing = $this->existing($actor, $data['idempotency_key'])) {
            return $existing;
        }

        $from = (int) $data['from_shop_id'];
        $to = (int) $data['to_shop_id'];

        if (! self::allowed($actor, $from)) {
            throw new AuthorizationException;
        }

        $imeis = $this->checkImeis($data['imeis'] ?? []);
        $accessories = array_values(array_filter($data['accessories'] ?? [], fn ($line) => (int) $line['quantity'] > 0));

        if ($imeis === [] && $accessories === []) {
            throw new StockRuleViolation(['imeis' => 'Ajoutez au moins un appareil ou un accessoire.']);
        }
        if ($to === $from || ! Shop::whereKey($to)->where('is_active', true)->exists()) {
            throw new StockRuleViolation(['to_shop_id' => 'Choisissez une autre boutique, active.']);
        }

        try {
            return DB::transaction(function () use ($actor, $data, $from, $to, $imeis, $accessories) {
                // Verrou sur les deux boutiques : numéro du transfert et inventaire revérifié sous verrou.
                InventoryGuard::lockAndEnsure($from, $to);
                $shop = Shop::findOrFail($from);
                $sequence = StockTransfer::withoutGlobalScopes()->where('from_shop_id', $from)->count() + 1;

                $transfer = StockTransfer::create([
                    'from_shop_id' => $from,
                    'to_shop_id' => $to,
                    'number' => sprintf('%s-T%04d', $shop->receipt_prefix, $sequence),
                    'status' => TransferStatus::EnTransit,
                    'note' => $data['note'] ?? null,
                    'sent_by' => $actor->id,
                    'sent_at' => now(),
                    'idempotency_key' => $data['idempotency_key'],
                ]);

                foreach ($imeis as $index => $imei) {
                    $this->sendDevice($actor, $transfer, $index, $imei);
                }
                foreach ($accessories as $index => $line) {
                    $this->sendProduct($actor, $transfer, $index, $line);
                }

                $this->logTransfer($actor, $transfer, $from, 'Transfert envoyé', ['to_shop_id' => $to]);

                return $transfer;
            });
        } catch (QueryException $e) {
            if ($existing = $this->existing($actor, $data['idempotency_key'])) {
                return $existing;
            }

            throw $e;
        }
    }

    /** Un jeton d'une autre boutique est refusé, même par celle qui reçoit le transfert. */
    private function existing(User $actor, string $key): ?StockTransfer
    {
        $transfer = StockTransfer::withoutGlobalScopes()->where('idempotency_key', $key)->first();
        if ($transfer && ! self::allowed($actor, $transfer->from_shop_id)) {
            throw new AuthorizationException;
        }

        return $transfer;
    }

    /** @return list<string> */
    private function checkImeis(array $imeis): array
    {
        $seen = [];
        foreach (array_values($imeis) as $index => $raw) {
            $imei = Imei::normalize((string) $raw);
            if (! Imei::isWellFormed($imei)) {
                throw new StockRuleViolation(["imeis.$index" => "L'IMEI doit compter 15 chiffres."]);
            }
            if (in_array($imei, $seen, true)) {
                throw new StockRuleViolation(["imeis.$index" => 'Cet IMEI est saisi deux fois.']);
            }
            $seen[] = $imei;
        }

        return $seen;
    }

    private function sendDevice(User $actor, StockTransfer $transfer, int $index, string $imei): void
    {
        $device = Device::withoutGlobalScope('shop')
            ->where('shop_id', $transfer->from_shop_id)->where('imei', $imei)->lockForUpdate()->first();

        if (! $device) {
            throw new StockRuleViolation(["imeis.$index" => 'IMEI introuvable dans le stock de la boutique d\'envoi.']);
        }
        if (! in_array($device->status, self::SENDABLE, true)) {
            throw new StockRuleViolation(["imeis.$index" => 'Cet appareil est « '.$device->status->label().' » : il ne peut pas être transféré.']);
        }

        $previous = $device->status;
        $device->status = DeviceStatus::EnTransit;
        $device->save();

        $transfer->items()->create([
            'item_type' => $device->getMorphClass(),
            'item_id' => $device->id,
            'quantity_sent' => 1,
            'previous_status' => $previous,
            'unit_cost' => $device->costPrice(),
        ]);

        $this->movement($actor, $transfer, $device->getMorphClass(), $device->id, -1, $device->costPrice());
    }

    private function sendProduct(User $actor, StockTransfer $transfer, int $index, array $line): void
    {
        $quantity = (int) $line['quantity'];
        $product = Product::withoutGlobalScope('shop')
            ->where('shop_id', $transfer->from_shop_id)->whereKey($line['product_id'])->lockForUpdate()->first();

        if (! $product) {
            throw new StockRuleViolation(["accessories.$index.product_id" => 'Accessoire introuvable dans le stock de la boutique d\'envoi.']);
        }
        if ($quantity > $product->quantity) {
            throw new StockRuleViolation(["accessories.$index.quantity" => "Il n'en reste que {$product->quantity} en stock."]);
        }

        $product->quantity -= $quantity;
        $product->save();

        $transfer->items()->create([
            'item_type' => $product->getMorphClass(),
            'item_id' => $product->id,
            'quantity_sent' => $quantity,
            'unit_cost' => $product->average_cost,
        ]);

        $this->movement($actor, $transfer, $product->getMorphClass(), $product->id, -$quantity, $product->average_cost);
    }

    private function movement(User $actor, StockTransfer $transfer, string $type, int $id, int $quantity, int $unitCost): void
    {
        $this->transferMovement($actor, $transfer, $transfer->from_shop_id, $type, $id, MovementType::TransfertSortie, $quantity, $unitCost);
    }
}
