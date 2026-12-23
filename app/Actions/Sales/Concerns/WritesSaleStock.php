<?php

namespace App\Actions\Sales\Concerns;

use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\MobileNetwork;
use App\Enums\MovementType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Cash;
use App\Support\DiscountSplit;
use App\Support\PaymentParts;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Écritures communes aux actions de vente (enregistrement, abandon, annulation, encaissement).
 * À appeler dans une transaction.
 *
 * Ordre des verrous, partout : boutique -> vente -> lignes de la vente (appareils et lignes d'accessoires, dans
 * l'ordre des lignes), comme SendTransfer et RecordPurchase qui verrouillent la boutique d'abord. Chaque action
 * appelle lockShop() puis lockSale() en premier, et revérifie le statut après ce verrou.
 */
trait WritesSaleStock
{
    /**
     * Lignes d'une nouvelle vente (prix et coût copiés, remise répartie), sorties du stock.
     *
     * @param  list<array<string, mixed>>  $lines  voir ChecksSaleInput::deviceLine() et productLine()
     */
    protected function addLines(User $actor, Sale $sale, array $lines, int $discount, DeviceStatus $deviceStatus, ?string $reason): void
    {
        $totals = array_map(fn (array $l) => $l['unit_price'] * $l['quantity'], $lines);
        $shares = DiscountSplit::split($totals, $discount);

        foreach ($lines as $key => $line) {
            $item = $sale->items()->create([
                'item_type' => $line['model']->getMorphClass(),
                'item_id' => $line['model']->id,
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'discount_share' => $shares[$key],
                'line_total' => $totals[$key] - $shares[$key],
                'unit_cost' => $line['unit_cost'],
                // Appareil seulement : sa fiche change ensuite, les rapports lisent cette copie.
                'condition' => $line['condition'] ?? null,
                'purchase_id' => $line['purchase_id'] ?? null,
                'previous_status' => $line['previous_status'],
                'label' => $line['label'],
            ]);

            $this->takeOut($actor, $sale, $item, $deviceStatus, $reason);
        }
    }

    /** Nouvelle remise d'une vente en attente : répartie sur les lignes, total recalculé. La vente reste à enregistrer. */
    protected function resplitDiscount(Sale $sale, int $discount): void
    {
        $items = $sale->items()->get();
        $totals = $items->map(fn (SaleItem $i) => $i->unit_price * $i->quantity)->all();
        $shares = DiscountSplit::split($totals, $discount);
        foreach ($items as $key => $item) {
            $item->discount_share = $shares[$key];
            $item->line_total = $totals[$key] - $shares[$key];
            $item->save();
        }

        $sale->discount = $discount;
        $sale->total = $sale->subtotal - $discount;
    }

    /** Sort une ligne du stock : l'appareil prend le statut donné, l'accessoire perd la quantité vendue. */
    protected function takeOut(User $actor, Sale $sale, SaleItem $item, DeviceStatus $deviceStatus, ?string $reason): void
    {
        if ($item->isDevice()) {
            $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
            $device->status = $deviceStatus;
            $device->save();
        } else {
            $product = Product::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
            $product->quantity -= $item->quantity;
            $product->save();
        }

        $this->saleMovement($actor, $sale, $item, MovementType::Vente, -$item->quantity, $reason);
    }

    /** Vente encaissée ou crédit signé : les appareils réservés par cette vente sont remis au client. */
    protected function handOver(Sale $sale): void
    {
        foreach ($sale->items()->get()->filter->isDevice() as $item) {
            $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
            if ($device->status !== DeviceStatus::Reserve) {
                throw new StockRuleViolation(['sale' => "L'appareil {$device->imei} n'est plus réservé pour cette vente."]);
            }
            $device->status = DeviceStatus::Vendu;
            $device->save();
        }
    }

    /** Remet en stock les lignes (abandon, annulation), sauf celles déjà rendues en SAV (revenues par le SAV). */
    protected function putBack(User $actor, Sale $sale, string $reason): void
    {
        $items = $sale->items()->whereNull('returned_at')->get();
        $this->ensureDevicesStillHeld($sale, $items);

        foreach ($items as $item) {
            if ($item->isDevice()) {
                $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
                $device->status = $item->previous_status ?? DeviceStatus::EnStock;
                $device->save();
            } else {
                $product = Product::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
                $product->quantity += $item->quantity;
                $product->save();
            }

            $this->saleMovement($actor, $sale, $item, MovementType::Annulation, $item->quantity, $reason);
        }
    }

    /**
     * Un appareil vendu peut être racheté : sa ligne sert alors à un nouveau cycle (en stock, rendu au fournisseur, revendu,
     * dans une autre boutique…) et la vente n'a plus à la reprendre. Il est encore à elle s'il a le statut qu'elle lui a donné
     * et si son dernier mouvement est cette vente : « vendu » seul ne dit pas par quelle vente ou quel échange.
     *
     * @param  Collection<int, SaleItem>  $items
     */
    private function ensureDevicesStillHeld(Sale $sale, Collection $items): void
    {
        $held = $sale->status->isOpen() ? DeviceStatus::Reserve : DeviceStatus::Vendu;

        foreach ($items->filter->isDevice() as $item) {
            $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
            $last = StockMovement::withoutGlobalScope('shop')->where('item_type', $item->item_type)->where('item_id', $item->item_id)
                ->latest('id')->first();

            if ($device->status !== $held || $last?->type !== MovementType::Vente
                || $last->document_type !== $sale->getMorphClass() || $last->document_id !== $sale->id) {
                throw new StockRuleViolation(['sale' => "L'appareil IMEI {$device->imei} a changé de situation depuis cette vente (racheté, revendu ou rendu) : elle ne peut plus être annulée."]);
            }
        }
    }

    private function saleMovement(User $actor, Sale $sale, SaleItem $item, MovementType $type, int $quantity, ?string $reason): void
    {
        StockMovement::create([
            'shop_id' => $sale->shop_id,
            'item_type' => $item->item_type,
            'item_id' => $item->item_id,
            'type' => $type,
            'quantity' => $quantity,
            'unit_cost' => $item->unit_cost,
            'reason' => $reason,
            'document_type' => $sale->getMorphClass(),
            'document_id' => $sale->id,
            'user_id' => $actor->id,
        ]);
    }

    /**
     * Parts de paiement normalisées, somme exactement égale au total (voir PaymentParts::check).
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array{method: PaymentMethod, network: ?MobileNetwork, reference: ?string, amount: int}>
     */
    protected function checkPayments(int $total, array $parts): array
    {
        return PaymentParts::check($total, $parts);
    }

    /**
     * Chaque paiement écrit aussi sa ligne de caisse (même transaction, sous le verrou de la boutique).
     *
     * @param  list<array{method: PaymentMethod, network: ?MobileNetwork, reference: ?string, amount: int}>  $parts
     */
    protected function writePayments(User $actor, Sale $sale, array $parts, PaymentKind $kind, CashPlace $place = CashPlace::Tiroir, ?CashMovementType $type = null, ?int $creditPaymentId = null): void
    {
        foreach ($parts as $part) {
            $payment = Payment::create([
                'shop_id' => $sale->shop_id,
                'sale_id' => $sale->id,
                'credit_payment_id' => $creditPaymentId,
                'kind' => $kind,
                'method' => $part['method'],
                'network' => $part['network'],
                'reference' => $part['reference'],
                'amount' => $part['amount'],
                'user_id' => $actor->id,
            ]);
            Cash::recordPayment($payment, $place, $type);
        }
    }

    /** Premier ordre de la transaction : verrou de la boutique, avant toute autre lecture (instantané frais). */
    protected function lockShop(int $shopId): Shop
    {
        return Shop::whereKey($shopId)->lockForUpdate()->firstOrFail();
    }

    /** Deuxième verrou de la transaction : la vente, relue fraîche (son statut a pu changer entre-temps). */
    protected function lockSale(Sale $sale): Sale
    {
        return Sale::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($sale->id);
    }

    /** Numéro de reçu de la boutique, attribué à l'encaissement sous le verrou de la boutique. */
    protected function assignNumber(Sale $sale): void
    {
        $shop = $this->lockShop($sale->shop_id);
        // Suite du plus grand numéro de la boutique (pas un décompte : un trou ne doit jamais provoquer de doublon).
        $max = (int) Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->whereNotNull('number')
            ->max(DB::raw("CAST(SUBSTRING_INDEX(number, '-V', -1) AS UNSIGNED)"));
        $sequence = $max + 1;

        $sale->number = sprintf('%s-V%05d', $shop->receipt_prefix, $sequence);
        $sale->save();
    }

    protected function logSale(User $actor, Sale $sale, string $description, array $properties = []): void
    {
        activity('vente')
            ->performedOn($sale)
            ->causedBy($actor)
            ->withProperties(['number' => $sale->number] + $properties)
            ->tap(fn ($activity) => $activity->shop_id = $sale->shop_id)
            ->log($description);
    }
}
