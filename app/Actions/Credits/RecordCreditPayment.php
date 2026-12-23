<?php

namespace App\Actions\Credits;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Enums\PaymentKind;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPayment;
use App\Models\CreditPlan;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Paiement d'échéance dans la boutique de la vente : de la plus ancienne à la plus récente, la pénalité puis le montant ; le
 * surplus passe aux suivantes. Aucun paiement pendant le délai de rétractation. Le dernier franc solde le crédit.
 */
class RecordCreditPayment
{
    use ChecksCashEntry, WritesCredit, WritesSaleStock;

    public static function allowed(User $actor, CreditPlan $plan): bool
    {
        return self::canCollect($actor, $plan->shop_id) && $plan->isRunning() && ! $plan->inWithdrawalPeriod();
    }

    /** @param  list<array<string, mixed>>  $payments  parts par moyen de paiement, somme égale au montant */
    public function handle(User $actor, CreditPlan $plan, mixed $amount, array $payments, string $key): CreditPayment
    {
        if (! self::canCollect($actor, $plan->shop_id)) {
            throw new AuthorizationException;
        }
        if ($existing = $this->replayedPayment($actor, $key)) {
            return $existing;
        }
        $amount = $this->positiveAmount($amount);

        try {
            return DB::transaction(function () use ($actor, $plan, $amount, $payments, $key) {
                $shop = $this->lockShop($plan->shop_id);
                if ($existing = $this->replayedPayment($actor, $key)) {
                    return $existing;
                }
                $sale = $this->lockSale($plan->sale);
                $plan = $this->lockPlan($plan)->setRelation('sale', $sale);

                return $this->record($actor, $shop, $plan, $amount, $payments, $key);
            });
        } catch (QueryException $e) {
            if ($existing = $this->replayedPayment($actor, $key)) {
                return $existing;
            }

            throw $e;
        }
    }

    private function record(User $actor, Shop $shop, CreditPlan $plan, int $amount, array $payments, string $key): CreditPayment
    {
        if (! $plan->isRunning()) {
            throw new StockRuleViolation(['amount' => "Ce crédit n'est pas en cours : rien à encaisser."]);
        }
        if ($plan->inWithdrawalPeriod()) {
            throw new StockRuleViolation(['amount' => "Aucun paiement avant la fin du délai de rétractation, le {$plan->withdrawal_ends_on->format('d/m/Y')} inclus."]);
        }

        $installments = $this->lockInstallments($plan);
        $owed = $plan->owed();
        if ($amount > $owed) {
            throw new StockRuleViolation(['amount' => 'Le client ne doit plus que '.fcfa($owed).', pénalités comprises.']);
        }
        $parts = $this->checkPayments($amount, $payments);

        $left = $amount;
        $shares = [];
        foreach ($installments as $installment) {
            $penalty = min($left, $plan->penaltyOf($installment));
            $principal = min($left - $penalty, $installment->remaining());
            $left -= $penalty + $principal;
            if ($penalty + $principal > 0) {
                $shares[] = ['installment' => $installment, 'penalty' => $penalty, 'principal' => $principal];
            }
            if ($left === 0) {
                break;
            }
        }

        $payment = CreditPayment::create([
            'shop_id' => $plan->shop_id,
            'credit_plan_id' => $plan->id,
            'number' => $this->nextCreditNumber($shop, CreditPayment::class, 'E', 5),
            'amount' => $amount,
            'principal' => array_sum(array_column($shares, 'principal')),
            'penalty' => array_sum(array_column($shares, 'penalty')),
            'balance_after' => $owed - $amount,
            'user_id' => $actor->id,
            'idempotency_key' => $key,
        ]);
        foreach ($shares as $share) {
            $this->allocate($payment, $share['installment'], today()->toDateString(), $share['principal'], $share['penalty']);
        }
        $this->writePayments($actor, $plan->sale, $parts, PaymentKind::Encaissement, CashPlace::Tiroir, CashMovementType::Echeance, $payment->id);

        $this->logCredit($actor, $plan, "Paiement d'échéance", ['receipt' => $payment->number, 'amount' => $amount, 'penalty' => $payment->penalty, 'balance' => $payment->balance_after]);
        if ($payment->balance_after === 0) {
            $plan->state = CreditState::Solde;
            $plan->settled_at = now();
            $plan->save();
            $this->logCredit($actor, $plan, 'Crédit soldé');
        }

        return $payment;
    }

    private static function canCollect(User $actor, int $shopId): bool
    {
        return self::inShop($actor, $shopId) && $actor->can('ventes.vendre');
    }

    private function replayedPayment(User $actor, string $key): ?CreditPayment
    {
        $payment = CreditPayment::withoutGlobalScope('shop')->where('idempotency_key', $key)->first();
        if ($payment && ! self::inShop($actor, $payment->shop_id)) {
            throw new AuthorizationException;
        }

        return $payment;
    }
}
