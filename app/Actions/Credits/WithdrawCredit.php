<?php

namespace App\Actions\Credits;

use App\Actions\Sales\CancelSale;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Models\Sale;
use App\Models\User;

/**
 * Rétractation du client, jusqu'au dernier jour du délai inclus : les règles de l'annulation, avec un autre droit. Aucune
 * échéance n'a pu être payée pendant ce délai : seul l'acompte est rendu.
 */
class WithdrawCredit extends CancelSale
{
    public const REASON = 'Rétractation du client';

    protected const CREDIT_END = CreditState::Retracte;

    public static function allowed(User $actor, Sale $sale, ?CashPlace $place = null): bool
    {
        return $actor->can('credits.gerer')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && (bool) $sale->creditPlan?->inWithdrawalPeriod();
    }
}
