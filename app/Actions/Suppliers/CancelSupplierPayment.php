<?php

namespace App\Actions\Suppliers;

use App\Actions\Suppliers\Concerns\WritesSupplierPayment;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\SupplierPaymentKind;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Annulation, une seule fois et par le patron, d'un paiement ou d'un avoir remboursé. Venu de la caisse, l'argent y revient
 * (ou en ressort, selon la règle du solde) dans la période en cours : une journée clôturée ne change jamais.
 */
class CancelSupplierPayment
{
    use WritesSupplierPayment;

    public static function allowed(User $actor, SupplierPayment $payment): bool
    {
        return $actor->isPatron() && self::cancellable($payment);
    }

    /** $place : tiroir ou coffre, celui d'origine par défaut ; sans objet pour un paiement par banque ou hors caisse. */
    public function handle(User $actor, SupplierPayment $payment, ?string $reason, ?CashPlace $place = null): SupplierPayment
    {
        if (! $actor->isPatron()) {
            throw new AuthorizationException;
        }

        $reason = $this->requiredReason($reason);

        return DB::transaction(function () use ($actor, $payment, $reason, $place) {
            $this->lockShop($payment->shop_id);

            // Lu sous le verrou : un second envoi trouve l'annulation du premier.
            if (! self::cancellable($payment)) {
                throw new StockRuleViolation(['payment' => 'Ce paiement est déjà annulé ou ne peut pas être annulé.']);
            }

            $supplier = $payment->supplier;
            $fromCash = $payment->source === SupplierPaymentSource::Caisse;
            $place = $fromCash ? $place ?? $payment->cashMovement->place : null;
            $refund = $payment->kind === SupplierPaymentKind::RemboursementAvoir;
            $before = SupplierAccount::balance($supplier->id, $payment->shop_id);

            $cancellation = $this->writeDocument(
                $actor, $supplier, $payment->shop_id, $payment->source, $place, $payment->bucket,
                $refund ? -$payment->amount : $payment->amount,
                CashMovementType::AnnulationFournisseur,
                ($refund ? 'Annulation avoir remboursé par ' : 'Annulation paiement fournisseur ').$supplier->name,
                [
                    'kind' => SupplierPaymentKind::Annulation,
                    'cancels_id' => $payment->id,
                    'reference' => $payment->reference,
                    'paid_on' => today()->toDateString(),
                    'note' => $reason,
                ],
            );
            SupplierAccount::reverse($payment, $cancellation, $actor);

            $this->logSupplier($actor, $cancellation, $refund ? 'Avoir remboursé annulé' : 'Paiement annulé', [
                'supplier' => $supplier->name, 'source' => $payment->source->value, 'place' => $place?->value,
                'bucket' => $payment->bucket?->value, 'amount' => $payment->amount, 'reference' => $payment->reference,
                'paid_on' => $payment->paid_on->toDateString(), 'reason' => $reason,
                'balance_before' => $before, 'balance_after' => SupplierAccount::balance($supplier->id, $payment->shop_id),
            ]);

            return $cancellation;
        });
    }

    private static function cancellable(SupplierPayment $payment): bool
    {
        return $payment->kind !== SupplierPaymentKind::Annulation && ! $payment->cancellation()->exists();
    }
}
