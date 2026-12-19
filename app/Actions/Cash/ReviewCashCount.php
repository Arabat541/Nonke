<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashClosingStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\CashClosing;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Le gérant de la boutique (ou le patron), jamais le compteur, valide le comptage ou le renvoie au recomptage. */
class ReviewCashCount
{
    use LocksShop;

    public static function allowed(User $actor, CashClosing $closing): bool
    {
        return $actor->can('caisse.verifier')
            && ($actor->isPatron() || $actor->shop_id === $closing->shop_id)
            && $closing->status === CashClosingStatus::Comptee
            && $actor->id !== $closing->counted_by;
    }

    public function handle(User $actor, CashClosing $closing, bool $approve, ?string $note = null): CashClosing
    {
        if (! self::allowed($actor, $closing)) {
            throw new AuthorizationException;
        }

        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        if (! $approve && $note === null) {
            throw new StockRuleViolation(['note' => 'Indiquez le motif du renvoi au recomptage.']);
        }

        return DB::transaction(function () use ($actor, $closing, $approve, $note) {
            $this->lockShop($closing->shop_id);
            $closing = CashClosing::withoutGlobalScopes()->lockForUpdate()->findOrFail($closing->id);

            // Relu sous verrou : un recomptage a pu changer le compteur entre-temps.
            if (! self::allowed($actor, $closing)) {
                throw new StockRuleViolation(['closing' => "Ce comptage n'est plus à vérifier."]);
            }

            if ($approve) {
                $closing->fill(['status' => CashClosingStatus::Verifiee, 'verified_by' => $actor->id, 'verified_at' => now()])->save();
                $this->logCash($actor, $closing, $closing->shop_id, 'Caisse vérifiée', [
                    'counted' => $closing->counted, 'differences' => $closing->differences,
                ]);
            } else {
                $closing->fill(['status' => CashClosingStatus::ARecompter, 'recount_note' => $note])->save();
                $this->logCash($actor, $closing, $closing->shop_id, 'Caisse renvoyée au recomptage', ['note' => $note]);
            }

            return $closing;
        });
    }
}
