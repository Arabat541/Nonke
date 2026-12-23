<?php

namespace App\Actions\Credits;

use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPlan;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Mise en demeure d'un client en défaut : la date compte pour le délai. Renvoyée pour le même retard, elle ne change pas. */
class RecordFormalNotice
{
    use WritesCredit, WritesSaleStock;

    public static function allowed(User $actor, CreditPlan $plan): bool
    {
        return self::canManage($actor, $plan) && $plan->isInDefault();
    }

    public function handle(User $actor, CreditPlan $plan): CreditPlan
    {
        if (! self::canManage($actor, $plan)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $plan) {
            $this->lockShop($plan->shop_id);
            $plan = $this->lockPlan($plan);
            if (! $plan->isInDefault()) {
                throw new StockRuleViolation(['credit' => "Ce crédit n'est pas en défaut : au moins ".CreditPlan::DEFAULT_INSTALLMENTS." échéances impayées, ou la dernière date du contrat passée, et {$plan->default_days} jours de retard."]);
            }
            if ($plan->noticeEndsOn() === null) {
                $plan->formal_notice_at = now();
                $plan->formal_notice_by = $actor->id;
                $plan->save();
                $this->logCredit($actor, $plan, 'Mise en demeure envoyée', ['amount' => $plan->overdueAmount()]);
            }

            return $plan;
        });
    }

    private static function canManage(User $actor, CreditPlan $plan): bool
    {
        return self::inShop($actor, $plan->shop_id) && $actor->can('credits.gerer');
    }
}
