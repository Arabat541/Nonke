<?php

namespace App\Actions\AfterSales;

use App\Actions\AfterSales\Concerns\DecidesAfterSale;
use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Models\AfterSale;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Décision « réparation » : le SAV passe en réparation, l'appareil reste vendu (chez la boutique ou le réparateur). */
class StartRepair
{
    use DecidesAfterSale;

    public static function allowed(User $actor, AfterSale $afterSale): bool
    {
        return self::canDecide($actor, $afterSale) && $afterSale->status === AfterSaleStatus::Ouvert;
    }

    public function handle(User $actor, AfterSale $afterSale, ?string $note): AfterSale
    {
        if (! self::canDecide($actor, $afterSale)) {
            throw new AuthorizationException;
        }

        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        return DB::transaction(function () use ($actor, $afterSale, $note) {
            $afterSale = $this->lockAfterSale($afterSale, AfterSaleStatus::Ouvert);

            $afterSale->status = AfterSaleStatus::EnReparation;
            $afterSale->decision = AfterSaleDecision::Reparation;
            $afterSale->decided_by = $actor->id;
            $afterSale->decided_at = now();
            $afterSale->decision_note = $note;
            $afterSale->save();

            $this->logAfterSale($actor, $afterSale, 'Réparation lancée', [
                'status_before' => AfterSaleStatus::Ouvert->value, 'status_after' => $afterSale->status->value, 'note' => $note,
            ]);

            return $afterSale;
        });
    }
}
