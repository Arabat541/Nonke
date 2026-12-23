<?php

namespace App\Actions\Credits;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Enums\PaymentKind;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPayment;
use App\Models\CreditPlan;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Le patron annule le dernier paiement d'un crédit (erreur de saisie) : l'argent ressort par les mêmes moyens, et les
 * échéances redeviennent ce qu'elles étaient, aux mêmes dates. Un crédit soldé se rouvre.
 */
class CancelCreditPayment
{
    use ChecksCashEntry, WritesCredit, WritesSaleStock;

    public static function allowed(User $actor, CreditPayment $payment): bool
    {
        return $actor->isPatron() && in_array($payment->plan->state, [CreditState::EnCours, CreditState::Solde], true)
            && self::lastOf($payment->plan)?->is($payment);
    }

    public function handle(User $actor, CreditPayment $payment, ?string $reason, CashPlace $place): CreditPayment
    {
        if (! $actor->isPatron()) {
            throw new AuthorizationException;
        }
        $reason = $this->requiredReason($reason);

        return DB::transaction(function () use ($actor, $payment, $reason, $place) {
            $shop = $this->lockShop($payment->shop_id);
            $sale = $this->lockSale($payment->plan->sale);
            $plan = $this->lockPlan($payment->plan)->setRelation('sale', $sale);
            if (! in_array($plan->state, [CreditState::EnCours, CreditState::Solde], true)) {
                throw new StockRuleViolation(['payment' => "Ce crédit est arrêté : ses paiements ne s'annulent plus."]);
            }
            if (! self::lastOf($plan)?->is($payment)) {
                throw new StockRuleViolation(['payment' => 'Seul le dernier paiement peut être annulé, et une seule fois.']);
            }

            $installments = $this->lockInstallments($plan)->keyBy('id');
            $plan->state = CreditState::EnCours;
            $plan->settled_at = null;
            $plan->save();

            $cancel = CreditPayment::create([
                'shop_id' => $plan->shop_id,
                'credit_plan_id' => $plan->id,
                'number' => $this->nextCreditNumber($shop, CreditPayment::class, 'E', 5),
                'amount' => -$payment->amount,
                'principal' => -$payment->principal,
                'penalty' => -$payment->penalty,
                // Hors pénalités : elles se recalculent chaque jour.
                'balance_after' => $plan->balance() + $payment->principal,
                'cancels_id' => $payment->id,
                'reason' => $reason,
                'user_id' => $actor->id,
            ]);
            foreach ($payment->allocations as $share) {
                $this->allocate($cancel, $installments[$share->installment_id], $share->paid_on->toDateString(), -$share->principal, -$share->penalty);
            }

            $parts = $payment->payments()->withoutGlobalScope('shop')->get()
                ->map(fn ($p) => ['method' => $p->method, 'network' => $p->network, 'reference' => $p->reference, 'amount' => $p->amount])->all();
            $this->writePayments($actor, $sale, $parts, PaymentKind::Remboursement, $place, null, $cancel->id);

            $this->logCredit($actor, $plan, "Paiement d'échéance annulé", [
                'receipt' => $payment->number, 'amount' => $payment->amount, 'reason' => $reason, 'place' => $place->value,
            ]);

            return $cancel;
        });
    }

    /** Dernier paiement pas encore annulé. */
    private static function lastOf(CreditPlan $plan): ?CreditPayment
    {
        return CreditPayment::withoutGlobalScope('shop')->where('credit_plan_id', $plan->id)
            ->whereNull('cancels_id')->whereDoesntHave('cancellation', fn ($q) => $q->withoutGlobalScope('shop'))->latest('id')->first();
    }
}
