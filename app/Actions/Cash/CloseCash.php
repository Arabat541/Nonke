<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashClosingStatus;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\CashClosing;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Clôture d'un comptage vérifié : par poche, l'écart (compté − calculé) puis le versement du compté au coffre.
 * La somme des lignes du tiroir jusqu'au repère, avec ces lignes, vaut alors 0. Une clôture déjà faite est rendue
 * telle quelle (double envoi sans effet).
 */
class CloseCash
{
    use LocksShop;

    public static function allowed(User $actor, CashClosing $closing): bool
    {
        return $actor->can('caisse.compter_cloturer')
            && ($actor->isPatron() || $actor->shop_id === $closing->shop_id)
            && $closing->status === CashClosingStatus::Verifiee;
    }

    public function handle(User $actor, CashClosing $closing): CashClosing
    {
        if ($closing->status === CashClosingStatus::Cloturee) {
            return $closing;
        }

        if (! self::allowed($actor, $closing)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $closing) {
            $this->lockShop($closing->shop_id);
            $closing = CashClosing::withoutGlobalScopes()->lockForUpdate()->findOrFail($closing->id);

            if ($closing->status === CashClosingStatus::Cloturee) {
                return $closing;
            }
            if ($closing->status !== CashClosingStatus::Verifiee) {
                throw new StockRuleViolation(['closing' => "Ce comptage n'est plus vérifié : il ne peut pas être clôturé."]);
            }

            // Terminée d'abord : la réserve du compté (règle du solde après le repère) est levée pour le versement.
            $closing->fill(['status' => CashClosingStatus::Cloturee, 'closed_by' => $actor->id, 'closed_at' => now()])->save();

            foreach ($closing->counted as $key => $counted) {
                $bucket = CashBucket::from($key);
                $gap = $counted - $closing->expected[$key];

                if ($gap !== 0) {
                    Cash::write($closing->shop_id, CashPlace::Tiroir, $bucket, $gap, CashMovementType::EcartCloture, $actor, $closing, $closing->note);
                }
                if ($counted > 0) {
                    Cash::write($closing->shop_id, CashPlace::Tiroir, $bucket, -$counted, CashMovementType::VersCoffre, $actor, $closing);
                    Cash::write($closing->shop_id, CashPlace::Coffre, $bucket, $counted, CashMovementType::DepuisTiroir, $actor, $closing);
                }
            }

            $this->logCash($actor, $closing, $closing->shop_id, 'Caisse clôturée', [
                'counted' => $closing->counted, 'differences' => $closing->differences,
            ]);

            return $closing;
        });
    }
}
