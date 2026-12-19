<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\CashMovement;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Paiement (total ou partiel) d'un arrivage au fournisseur, avec l'argent du tiroir ou du coffre. */
class PaySupplier
{
    use ChecksCashEntry, LocksShop;

    public static function allowed(User $actor, Purchase $purchase, ?CashPlace $place = null): bool
    {
        return $actor->can('stock.acheter')
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && self::reachesShop($actor, $purchase->shop_id);
    }

    /** Un jeton déjà utilisé renvoie la ligne existante sans rien écrire. */
    public function handle(User $actor, Purchase $purchase, CashPlace $place, CashBucket $bucket, mixed $amount, ?string $reference, string $idempotencyKey): CashMovement
    {
        if (! self::allowed($actor, $purchase, $place)) {
            throw new AuthorizationException;
        }

        if ($existing = $this->existing($idempotencyKey)) {
            return $existing;
        }

        $amount = $this->positiveAmount($amount);
        $reference = $this->referenceFor($bucket, $reference);

        try {
            return DB::transaction(function () use ($actor, $purchase, $place, $bucket, $amount, $reference, $idempotencyKey) {
                $this->lockShop($purchase->shop_id);

                // Relu sous le verrou : un envoi simultané avec le même jeton a pu passer entre-temps.
                if ($existing = $this->existing($idempotencyKey)) {
                    return $existing;
                }

                $locked = Purchase::withoutGlobalScopes()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();

                $remaining = $locked->remaining();
                if ($amount > $remaining) {
                    throw new StockRuleViolation(['amount' => 'Reste à payer : '.fcfa($remaining).'.']);
                }

                $invoice = $locked->invoice_number ?: 'sans numéro';
                $reason = mb_substr("Arrivage n° {$locked->id} – {$locked->supplier} – facture {$invoice}", 0, 255);

                $movement = Cash::write(
                    $locked->shop_id, $place, $bucket, -$amount, CashMovementType::Fournisseur,
                    $actor, $locked, $reason, $reference, $idempotencyKey,
                );

                $this->logCash($actor, $movement, $locked->shop_id, 'Fournisseur payé', [
                    'purchase_id' => $locked->id, 'place' => $place->value, 'bucket' => $bucket->value, 'amount' => $amount,
                ]);

                return $movement;
            });
        } catch (QueryException $e) {
            if ($existing = $this->existing($idempotencyKey)) {
                return $existing;
            }

            throw $e;
        }
    }

    private function existing(string $key): ?CashMovement
    {
        return CashMovement::withoutGlobalScopes()->where('idempotency_key', $key)->first();
    }
}
