<?php

namespace App\Actions\Credits;

use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\ChecksSaleInput;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\CreditState;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPlan;
use App\Models\Sale;
use App\Models\User;
use App\Support\CreditSchedule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Change un crédit pas encore signé (remise, garantie, acompte, échéancier, référence) et refait le contrat à la date du
 * jour, sous le même numéro. L'article ne change pas. Un accord déjà donné reste, sauf si la remise change.
 */
class ChangeCreditTerms
{
    use ChecksSaleInput, WritesCredit, WritesSaleStock;

    public static function allowed(User $actor, CreditPlan $plan): bool
    {
        return RecordCredit::allowed($actor, $plan->shop_id)
            && $plan->state === CreditState::EnPreparation && $plan->sale->status->isOpen();
    }

    /** Contrat refait tel quel à la date du jour ; le montant par échéance monte au minimum s'il y a moins de dates. */
    public function refresh(User $actor, CreditPlan $plan): CreditPlan
    {
        $balance = $plan->sale->total - $plan->deposit;
        $dates = count($this->scheduleDates($plan->rhythm));

        return $this->handle($actor, $plan, [
            'discount' => $plan->sale->discount, 'warranty_days' => $plan->sale->warranty_days, 'rhythm' => $plan->rhythm->value,
            'deposit' => $plan->deposit, 'installment_amount' => max($plan->installment_amount, $dates ? CreditSchedule::minimum($balance, $dates) : 0),
        ] + $plan->only(['reference_name', 'reference_phone', 'reference_link']));
    }

    public function handle(User $actor, CreditPlan $plan, array $data): CreditPlan
    {
        if (! self::allowed($actor, $plan)) {
            throw new AuthorizationException;
        }
        $discount = $this->wholeNumber($data['discount'] ?? 0, 'discount', 'La remise doit être un nombre entier de FCFA, 0 ou plus.');
        $warranty = $this->wholeNumber($data['warranty_days'] ?? 0, 'warranty_days', 'La garantie doit être un nombre entier de jours, 0 ou plus.');

        return DB::transaction(function () use ($actor, $plan, $data, $discount, $warranty) {
            $this->lockShop($plan->shop_id);
            $sale = $this->lockSale($plan->sale);
            $plan = $this->lockPlan($plan);
            if ($plan->state !== CreditState::EnPreparation || ! $sale->status->isOpen()) {
                throw new StockRuleViolation(['credit' => "Ce crédit n'est plus modifiable."]);
            }
            if ($discount > $sale->subtotal) {
                throw new StockRuleViolation(['discount' => 'La remise ne peut pas dépasser le total de la vente.']);
            }

            $before = ['total' => $sale->total, 'deposit' => $plan->deposit];
            $previous = $sale->discount;
            if ($discount !== $previous) {
                if ($discount > 0 && ! $actor->can('remises.accorder')) {
                    throw new StockRuleViolation(['discount' => "Vous n'avez pas le droit d'accorder une remise."]);
                }
                $this->resplitDiscount($sale, $discount);
                $selfValidated = $discount > Sale::capFor($sale->subtotal) && $actor->can('remises.valider');
                $sale->discount_by = $discount > 0 ? $actor->id : null;
                $sale->validated_by = $selfValidated ? $actor->id : null;
                $sale->validated_at = $selfValidated ? now() : null;
            }
            $sale->warranty_days = $warranty;
            $sale->refused_by = null;
            $sale->refused_at = null;
            $sale->refusal_note = null;

            $plan->customer_identity_id = $this->checkIdentity($sale->customer, $plan->shop_id)->id;
            $plan->fill($this->checkTerms($data, $sale->total, $sale->customer));
            $plan->needs_patron = $plan->patron_approved_at !== null || $sale->customer->isLateAnywhere();

            $this->advance($sale, $plan);

            if ($discount !== $previous) {
                $this->logSale($actor, $sale, 'Remise modifiée', ['before' => $previous, 'after' => $discount, 'author_id' => $actor->id]);
            }
            $this->logCredit($actor, $plan, 'Contrat de crédit refait', [
                'total_before' => $before['total'], 'total' => $sale->total, 'deposit_before' => $before['deposit'], 'deposit' => $plan->deposit,
            ]);

            return $plan;
        });
    }
}
