<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\CashMovement;
use App\Models\RecurringExpense;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Paie une échéance d'une dépense récurrente : le gérant au montant prévu, le patron à n'importe quel montant. */
class ApproveRecurringExpense
{
    use ChecksCashEntry, LocksShop;

    public static function allowed(User $actor, RecurringExpense $expense): bool
    {
        return $actor->isPatron()
            || ($actor->can('depenses.approuver') && $actor->shop_id === $expense->shop_id && $expense->approvable_by_manager);
    }

    public function handle(User $actor, RecurringExpense $expense, CashPlace $place, CashBucket $bucket, mixed $amount, ?string $reference, ?string $dueOn): CashMovement
    {
        if (! self::allowed($actor, $expense)) {
            throw new AuthorizationException;
        }
        if ($place === CashPlace::Coffre && ! $actor->can('caisse.coffre')) {
            throw new StockRuleViolation(['place' => "Vous n'avez pas le droit de sortir de l'argent du coffre."]);
        }

        $amount = $this->positiveAmount($amount);
        $reference = $this->referenceFor($bucket, $reference);

        return DB::transaction(function () use ($actor, $expense, $place, $bucket, $amount, $reference, $dueOn) {
            $this->lockShop($expense->shop_id);
            $locked = RecurringExpense::withoutGlobalScopes()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isDue()) {
                throw new StockRuleViolation(['expense' => "Cette dépense n'est pas à approuver : aucune échéance n'est atteinte."]);
            }
            if ($dueOn !== $locked->next_due_on->toDateString()) {
                throw new StockRuleViolation(['expense' => 'Cette échéance a déjà été traitée.']);
            }
            if (! $actor->isPatron() && $amount !== $locked->planned_amount) {
                throw new StockRuleViolation(['amount' => 'Le gérant approuve au montant prévu ('.fcfa($locked->planned_amount).'). Pour un autre montant, demandez au patron.']);
            }

            $due = $locked->next_due_on;
            $movement = Cash::write(
                $locked->shop_id, $place, $bucket, -$amount, CashMovementType::Depense, $actor, $locked,
                mb_substr("{$locked->label} – échéance du {$due->format('d/m/Y')}", 0, 255), $reference,
            );

            $locked->forceFill(['next_due_on' => $locked->rhythm->next($due)])->save();

            $this->logCash($actor, $locked, $locked->shop_id, 'Dépense récurrente approuvée', [
                'place' => $place->value, 'bucket' => $bucket->value, 'amount' => $amount,
                'due_on' => $due->toDateString(), 'reason' => $locked->label,
            ]);

            return $movement;
        });
    }
}
