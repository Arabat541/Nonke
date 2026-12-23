<?php

namespace App\Actions\Stock;

use App\Actions\Suppliers\Concerns\WritesSupplierPayment;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceCondition;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Imei;
use App\Support\InventoryGuard;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Enregistre une facture fournisseur : appareils par IMEI, accessoires par quantité et dette au fournisseur,
 * dans une seule transaction, avec son règlement éventuel (payée en entier, en partie ou à crédit). Un jeton déjà
 * utilisé renvoie la facture existante sans rien écrire.
 */
class RecordPurchase
{
    use WritesSupplierPayment;

    /**
     * @param  array{shop_id: int, supplier_id: int, invoice_number: ?string, purchased_on: string, idempotency_key: string,
     *     due_on?: ?string, warranty_days?: ?int,
     *     settlement?: array{mode: 'entier'|'partiel'|'credit', source?: string, place?: ?string, bucket?: string, amount?: int, reference?: ?string, paid_on?: ?string},
     *     devices?: list<array{phone_model_id: int, imei: string, condition: string, acquisition_cost: int, sale_price?: ?int, storage?: ?string, color?: ?string}>,
     *     accessories?: list<array{accessory_id: int, quantity: int, unit_cost: int, sale_price?: ?int}>}  $data
     */
    public function handle(User $actor, array $data): Purchase
    {
        if ($existing = $this->existing($data['idempotency_key'])) {
            return $existing;
        }

        $settlement = $this->settlement($actor, (int) $data['shop_id'], $data['settlement'] ?? []);
        $devices = $this->checkImeis($data['devices'] ?? []);

        try {
            return DB::transaction(function () use ($actor, $data, $devices, $settlement) {
                InventoryGuard::lockAndEnsure((int) $data['shop_id']);
                $supplier = $this->activeSupplier((int) $data['supplier_id']);
                $purchase = Purchase::create([
                    'shop_id' => (int) $data['shop_id'],
                    'user_id' => $actor->id,
                    'supplier' => $supplier->name,
                    'supplier_id' => $supplier->id,
                    'invoice_number' => $data['invoice_number'] ?? null,
                    'purchased_on' => $data['purchased_on'],
                    'due_on' => $this->dueOn($supplier, $data['purchased_on'], $data['due_on'] ?? null),
                    'warranty_days' => (int) ($data['warranty_days'] ?? $supplier->warranty_days),
                    'total' => $this->total($devices, $data['accessories'] ?? []),
                    'idempotency_key' => $data['idempotency_key'],
                ]);

                foreach ($devices as $index => $line) {
                    $this->addDevice($actor, $purchase, $index, $line);
                }

                foreach ($data['accessories'] ?? [] as $line) {
                    $this->addAccessory($actor, $purchase, $line);
                }

                // Un avoir disponible chez ce fournisseur règle aussitôt cette dette (SupplierAccount::rebalance).
                if ($purchase->total > 0) {
                    SupplierAccount::charge($purchase, SupplierEntryType::Achat, $purchase->total, $purchase, $actor);
                }

                if ($settlement) {
                    $this->settle($actor, $supplier, $purchase, $settlement);
                }

                return $purchase;
            });
        } catch (QueryException $e) {
            // Double envoi simultané : le second bute sur le jeton unique, on renvoie le premier.
            if ($existing = $this->existing($data['idempotency_key'])) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * IMEI de l'arrivage dont la clé de contrôle est fausse : à revérifier, sans bloquer.
     *
     * @return list<string>
     */
    public function luhnWarnings(Purchase $purchase): array
    {
        $ids = $purchase->movements()->where('item_type', 'device')->pluck('item_id');

        return Device::withoutGlobalScope('shop')->whereIn('id', $ids)->orderBy('id')->pluck('imei')
            ->reject(fn (string $imei) => Imei::passesLuhn($imei))
            ->values()->all();
    }

    /** Verrou partagé, après la boutique : l'archivage (verrou exclusif) attend cette facture, ou elle voit la fiche archivée. */
    private function activeSupplier(int $id): Supplier
    {
        return Supplier::active()->whereKey($id)->sharedLock()->first()
            ?? throw new StockRuleViolation(['supplier_id' => 'Ce fournisseur est archivé ou introuvable.']);
    }

    /**
     * Le règlement demandé, droits vérifiés avant toute écriture ; null à crédit.
     *
     * @param  array<string, mixed>  $settlement
     * @return ?array{mode: string, source: SupplierPaymentSource, place: ?CashPlace, bucket: CashBucket, amount: mixed, reference: ?string, paid_on: ?string}
     */
    private function settlement(User $actor, int $shopId, array $settlement): ?array
    {
        $mode = $settlement['mode'] ?? 'credit';
        if ($mode === 'credit') {
            return null;
        }
        if (! in_array($mode, ['entier', 'partiel'], true)) {
            throw new StockRuleViolation(['settlement.mode' => 'Choisissez comment la facture est réglée.']);
        }

        $source = SupplierPaymentSource::from($settlement['source'] ?? 'caisse');
        $place = $source === SupplierPaymentSource::Caisse ? CashPlace::tryFrom($settlement['place'] ?? '') : null;
        if (! RecordSupplierPayment::allowed($actor, $shopId, $source, $place)) {
            throw new AuthorizationException;
        }

        return [
            'mode' => $mode,
            'source' => $source,
            'place' => $place,
            'bucket' => CashBucket::from($settlement['bucket'] ?? 'especes'),
            'amount' => $settlement['amount'] ?? null,
            'reference' => $settlement['reference'] ?? null,
            'paid_on' => $settlement['paid_on'] ?? null,
        ];
    }

    /**
     * Paie cette facture seule, après sa ligne `achat` : un avoir disponible l'a déjà réduite, on paie au plus ce qui
     * reste. Sans clé de paiement : le jeton de la facture protège du double envoi. Un refus annule toute la facture.
     */
    private function settle(User $actor, Supplier $supplier, Purchase $purchase, array $settlement): void
    {
        $due = $purchase->remaining();

        try {
            if ($settlement['mode'] === 'entier') {
                if ($due === 0) {
                    return;
                }
                $amount = $due;
            } else {
                $amount = $this->positiveAmount($settlement['amount']);
                if ($due === 0) {
                    throw new StockRuleViolation(['amount' => 'Rien à payer sur cette facture, avoir déduit : choisissez « Payée en entier » ou « À crédit ».']);
                }
            }

            $this->writePayment(
                $actor, $supplier, $purchase->shop_id, $settlement['source'], $settlement['place'], $settlement['bucket'], $amount,
                $this->referenceFor($settlement['bucket'], $settlement['reference']),
                $this->paymentDate($settlement['source'], $settlement['paid_on']),
                null, $purchase, null,
            );
        } catch (StockRuleViolation $e) {
            // Les champs du paiement sont ceux du bloc « Règlement » du formulaire.
            throw new StockRuleViolation(collect($e->errors)->mapWithKeys(fn (string $message, string $field) => ["settlement.$field" => $message])->all());
        }
    }

    /** Date limite de paiement : saisie, ou date de l'achat + délai habituel du fournisseur. */
    private function dueOn(Supplier $supplier, string $purchasedOn, ?string $dueOn): string
    {
        $purchased = Carbon::parse($purchasedOn)->startOfDay();
        $due = $dueOn ? Carbon::parse($dueOn)->startOfDay() : $purchased->copy()->addDays($supplier->payment_terms_days);
        if ($due->lt($purchased)) {
            throw new StockRuleViolation(['due_on' => "La date limite ne peut pas être avant la date de l'achat."]);
        }

        return $due->toDateString();
    }

    /** Total facturé par le fournisseur, figé à l'enregistrement : une correction de coût ne le change pas. */
    private function total(array $devices, array $accessories): int
    {
        return (int) array_sum(array_map(fn ($d) => (int) $d['acquisition_cost'], $devices))
            + (int) array_sum(array_map(fn ($a) => (int) $a['quantity'] * (int) $a['unit_cost'], $accessories));
    }

    private function existing(string $key): ?Purchase
    {
        return Purchase::withoutGlobalScope('shop')->where('idempotency_key', $key)->first();
    }

    /**
     * Format et doublons dans l'arrivage, vérifiés avant toute écriture.
     */
    private function checkImeis(array $devices): array
    {
        $seen = [];
        foreach ($devices as $index => $line) {
            $imei = Imei::normalize((string) $line['imei']);
            if (! Imei::isWellFormed($imei)) {
                throw new StockRuleViolation(["devices.$index.imei" => "L'IMEI doit compter 15 chiffres."]);
            }
            if (isset($seen[$imei])) {
                throw new StockRuleViolation(["devices.$index.imei" => 'Cet IMEI est saisi deux fois.']);
            }
            $seen[$imei] = true;
            $devices[$index]['imei'] = $imei;
        }

        return $devices;
    }

    private function addDevice(User $actor, Purchase $purchase, int $index, array $line): void
    {
        $condition = DeviceCondition::from($line['condition']);
        $canPrice = $condition === DeviceCondition::Neuf ? $actor->isPatron() : $actor->can('prix.fixer_occasion');

        // Unique dans tout le réseau : on cherche hors du filtre de boutique.
        $device = Device::withoutGlobalScope('shop')->where('imei', $line['imei'])->lockForUpdate()->first();

        if ($device && $device->status !== DeviceStatus::Vendu) {
            $where = $actor->isPatron() ? ' à '.Shop::find($device->shop_id)?->displayName() : '';
            throw new StockRuleViolation(["devices.$index.imei" => "Cet IMEI est déjà en stock{$where}."]);
        }

        $attributes = [
            'phone_model_id' => $line['phone_model_id'],
            'condition' => $condition,
            'status' => DeviceStatus::EnStock,
            'origin' => DeviceOrigin::Achat,
            'acquisition_cost' => (int) $line['acquisition_cost'],
            'repair_cost' => 0,
            'sale_price' => $canPrice && ($line['sale_price'] ?? null) !== null ? (int) $line['sale_price'] : null,
            'storage' => $line['storage'] ?? null,
            'color' => $line['color'] ?? null,
            'purchase_id' => $purchase->id,
        ];

        if ($device) {
            // Un appareil vendu qui revient garde sa ligne : nouveau cycle dans son historique.
            $device->moveToShop($purchase->shop_id)->fill($attributes)->save();
        } else {
            $device = Device::create(['shop_id' => $purchase->shop_id, 'imei' => $line['imei'], ...$attributes]);
        }

        $this->movement($actor, $purchase, $device->getMorphClass(), $device->id, 1, $device->acquisition_cost);
    }

    private function addAccessory(User $actor, Purchase $purchase, array $line): void
    {
        $quantity = (int) $line['quantity'];
        $unitCost = (int) $line['unit_cost'];

        $product = Product::withoutGlobalScope('shop')
            ->where('shop_id', $purchase->shop_id)
            ->where('accessory_id', $line['accessory_id'])
            ->lockForUpdate()->first()
            ?? Product::create(['shop_id' => $purchase->shop_id, 'accessory_id' => $line['accessory_id']]);

        // Coût moyen pondéré, arrondi au franc.
        $total = $product->quantity + $quantity;
        $product->average_cost = (int) round(($product->quantity * $product->average_cost + $quantity * $unitCost) / $total);
        $product->quantity = $total;

        if ($product->sale_price === null && ($line['sale_price'] ?? null) !== null && $actor->can('prix.fixer_occasion')) {
            $product->sale_price = (int) $line['sale_price'];
        }

        $product->save();

        $this->movement($actor, $purchase, $product->getMorphClass(), $product->id, $quantity, $unitCost);
    }

    private function movement(User $actor, Purchase $purchase, string $itemType, int $itemId, int $quantity, int $unitCost): void
    {
        StockMovement::create([
            'shop_id' => $purchase->shop_id,
            'item_type' => $itemType,
            'item_id' => $itemId,
            'type' => MovementType::Achat,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'document_type' => $purchase->getMorphClass(),
            'document_id' => $purchase->id,
            'user_id' => $actor->id,
        ]);
    }
}
