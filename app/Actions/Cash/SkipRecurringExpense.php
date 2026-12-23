<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\LocksShop;
use App\Exceptions\StockRuleViolation;
use App\Models\RecurringExpense;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Le patron ignore une échéance (payée hors caisse) : l'échéance avance, aucune sortie d'argent. */
class SkipRecurringExpense
{
    use LocksShop;

    public static function allowed(User $actor): bool
    {
        return $actor->isPatron();
    }

    public function handle(User $actor, RecurringExpense $expense, ?string $note, ?string $dueOn): void
    {
        if (! self::allowed($actor)) {
            throw new AuthorizationException;
        }

        $note = $note !== null ? trim($note) : '';
        if ($note === '') {
            throw new StockRuleViolation(['note' => 'La note est obligatoire pour ignorer une échéance.']);
        }
        if (mb_strlen($note) > 255) {
            throw new StockRuleViolation(['note' => 'La note ne doit pas dépasser 255 caractères.']);
        }

        DB::transaction(function () use ($actor, $expense, $note, $dueOn) {
            $this->lockShop($expense->shop_id);
            $locked = RecurringExpense::withoutGlobalScopes()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isDue()) {
                throw new StockRuleViolation(['expense' => "Cette dépense n'est pas à approuver : aucune échéance n'est atteinte."]);
            }

            if ($dueOn !== $locked->next_due_on->toDateString()) {
                throw new StockRuleViolation(['expense' => 'Cette échéance a déjà été traitée.']);
            }

            $due = $locked->next_due_on;
            $locked->forceFill(['next_due_on' => $locked->rhythm->next($due)])->save();

            $this->logCash($actor, $locked, $locked->shop_id, 'Échéance ignorée', [
                'due_on' => $due->toDateString(), 'reason' => $locked->label, 'note' => $note,
            ]);
        });
    }
}
