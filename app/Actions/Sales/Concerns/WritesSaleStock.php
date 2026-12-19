<?php

namespace App\Actions\Sales\Concerns;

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

    /** Remet en stock toutes les lignes (abandon, annulation). */
    protected function putBack(User $actor, Sale $sale, string $reason): void
    {
        foreach ($sale->items()->get() as $item) {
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
     * Normalise les parts de paiement et vérifie que leur somme est exactement le total.
     * Un total à 0 s'accepte sans part.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array{method: PaymentMethod, network: ?MobileNetwork, reference: ?string, amount: int}>
     */
    protected function checkPayments(int $total, array $parts): array
    {
        $clean = [];
        $sum = 0;

        foreach (array_values($parts) as $i => $part) {
            $method = PaymentMethod::tryFrom((string) ($part['method'] ?? ''));
            if (! $method) {
                throw new StockRuleViolation(["payments.$i.method" => 'Choisissez espèces ou mobile money.']);
            }

            $amount = $part['amount'] ?? null;
            if (! is_numeric($amount) || (int) $amount != $amount || (int) $amount <= 0) {
                throw new StockRuleViolation(["payments.$i.amount" => 'Le montant doit être un nombre entier de FCFA supérieur à 0.']);
            }

            $network = null;
            $reference = null;
            if ($method === PaymentMethod::MobileMoney) {
                $network = MobileNetwork::tryFrom((string) ($part['network'] ?? ''));
                if (! $network) {
                    throw new StockRuleViolation(["payments.$i.network" => 'Choisissez le réseau du paiement mobile.']);
                }
                $reference = trim((string) ($part['reference'] ?? ''));
                if ($reference === '') {
                    throw new StockRuleViolation(["payments.$i.reference" => 'La référence de la transaction est obligatoire.']);
                }
            }

            $clean[] = ['method' => $method, 'network' => $network, 'reference' => $reference, 'amount' => (int) $amount];
            $sum += (int) $amount;
        }

        if ($sum !== $total) {
            $message = $total === 0
                ? 'Aucun paiement à saisir : le total est de 0 FCFA.'
                : 'Les paiements ('.number_format($sum, 0, ',', ' ').' FCFA) doivent faire exactement le total ('.number_format($total, 0, ',', ' ').' FCFA).';

            throw new StockRuleViolation(['payments' => $message]);
        }

        return $clean;
    }

    /**
     * Chaque paiement écrit aussi sa ligne de caisse (même transaction, sous le verrou de la boutique).
     *
     * @param  list<array{method: PaymentMethod, network: ?MobileNetwork, reference: ?string, amount: int}>  $parts
     */
    protected function writePayments(User $actor, Sale $sale, array $parts, PaymentKind $kind, CashPlace $place = CashPlace::Tiroir): void
    {
        foreach ($parts as $part) {
            $payment = Payment::create([
                'shop_id' => $sale->shop_id,
                'sale_id' => $sale->id,
                'kind' => $kind,
                'method' => $part['method'],
                'network' => $part['network'],
                'reference' => $part['reference'],
                'amount' => $part['amount'],
                'user_id' => $actor->id,
            ]);
            Cash::recordPayment($payment, $place);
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
