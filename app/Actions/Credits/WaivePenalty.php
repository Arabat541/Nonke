<?php

namespace App\Actions\Credits;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPlan;
use App\Models\Installment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Le patron réduit ou annule la pénalité non payée d'une échéance. Une période de retard suivante s'ajoute normalement. */
class WaivePenalty
{
    use ChecksCashEntry, WritesCredit, WritesSaleStock;

    public static function allowed(User $actor, CreditPlan $plan): bool
    {
        return $actor->isPatron() && $plan->penaltiesDue() > 0;
    }

    public function handle(User $actor, Installment $installment, mixed $amount, ?string $reason): Installment
    {
        if (! $actor->isPatron()) {
            throw new AuthorizationException;
        }
        $amount = $this->positiveAmount($amount);
        $reason = $this->requiredReason($reason);

        return DB::transaction(function () use ($actor, $installment, $amount, $reason) {
            $this->lockShop($installment->shop_id);
            $plan = $this->lockPlan($installment->plan);
            $installment = $this->lockInstallments($plan)->firstWhere('id', $installment->id);

            $due = $plan->isRunning() ? $plan->penaltyOf($installment) : 0;
            if ($amount > $due) {
                throw new StockRuleViolation(['amount' => 'La pénalité non payée de cette échéance est de '.fcfa($due).'.']);
            }
            $installment->penalty_waived += $amount;
            $installment->save();
            $this->logCredit($actor, $plan, 'Pénalité réduite', [
                'position' => $installment->position, 'before' => $due, 'after' => $due - $amount, 'reason' => $reason,
            ]);

            return $installment;
        });
    }
}
