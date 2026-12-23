<?php

namespace App\Actions\AfterSales;

use App\Actions\AfterSales\Concerns\DecidesAfterSale;
use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Refus (défaut non couvert, par exemple une casse) : note obligatoire, ni stock ni caisse ne bougent. */
class RefuseAfterSale
{
    use DecidesAfterSale;

    public static function allowed(User $actor, AfterSale $afterSale): bool
    {
        return self::canDecide($actor, $afterSale) && $afterSale->status === AfterSaleStatus::Ouvert;
    }

    public function handle(User $actor, AfterSale $afterSale, string $note): AfterSale
    {
        if (! self::canDecide($actor, $afterSale)) {
            throw new AuthorizationException;
        }

        $note = trim($note);
        if ($note === '') {
            throw new StockRuleViolation(['decision_note' => 'Expliquez pourquoi le SAV est refusé.']);
        }

        return DB::transaction(function () use ($actor, $afterSale, $note) {
            $afterSale = $this->lockAfterSale($afterSale, AfterSaleStatus::Ouvert);

            $afterSale->status = AfterSaleStatus::Refuse;
            $afterSale->decision = AfterSaleDecision::Refus;
            $afterSale->decided_by = $actor->id;
            $afterSale->decided_at = now();
            $afterSale->decision_note = $note;
            $afterSale->closed_by = $actor->id;
            $afterSale->closed_at = now();
            $afterSale->save();

            $this->logAfterSale($actor, $afterSale, 'SAV refusé', [
                'status_before' => AfterSaleStatus::Ouvert->value, 'status_after' => $afterSale->status->value, 'note' => $note,
            ]);

            return $afterSale;
        });
    }
}
