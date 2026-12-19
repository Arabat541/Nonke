<?php

namespace App\Actions\Sales;

use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Annule une vente payée : articles remis en stock, chaque encaissement remboursé à l'identique. */
class CancelSale
{
    use WritesSaleStock;

    public static function allowed(User $actor, Sale $sale): bool
    {
        return $actor->can('ventes.annuler')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && $sale->status === SaleStatus::Payee;
    }

    public function handle(User $actor, Sale $sale, string $reason): Sale
    {
        if (! self::allowed($actor, $sale)) {
            throw new AuthorizationException;
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new StockRuleViolation(['reason' => 'Le motif est obligatoire.']);
        }
        if (mb_strlen($reason) > 255) {
            throw new StockRuleViolation(['reason' => 'Le motif ne doit pas dépasser 255 caractères.']);
        }

        return DB::transaction(function () use ($actor, $sale, $reason) {
            $this->lockShop($sale->shop_id);
            $sale = $this->lockSale($sale);

            if ($sale->status !== SaleStatus::Payee) {
                throw new StockRuleViolation(['sale' => 'Cette vente ne peut plus être annulée.']);
            }

            $this->putBack($actor, $sale, $reason);

            $parts = Payment::withoutGlobalScopes()->where('sale_id', $sale->id)
                ->where('kind', PaymentKind::Encaissement)->orderBy('id')->get()
                ->map(fn (Payment $p) => [
                    'method' => $p->method, 'network' => $p->network, 'reference' => $p->reference, 'amount' => $p->amount,
                ])->all();
            $this->writePayments($actor, $sale, $parts, PaymentKind::Remboursement);

            $sale->status = SaleStatus::Annulee;
            $sale->cancelled_by = $actor->id;
            $sale->cancelled_at = now();
            $sale->cancellation_reason = $reason;
            $sale->save();

            $this->logSale($actor, $sale, 'Vente annulée', [
                'reason' => $reason,
                'refunded' => array_sum(array_column($parts, 'amount')),
            ]);

            return $sale;
        });
    }
}
