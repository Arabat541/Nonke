<?php

namespace App\Actions\AfterSales;

use App\Actions\AfterSales\Concerns\DecidesAfterSale;
use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Enums\AfterSaleStatus;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Retour de réparation : le coût (≥ 0) est payé avec l'argent de la boutique, tiroir ou coffre (règle du solde),
 * comme une dépense. Il reste sur le SAV et ne change pas le prix de revient copié sur la ligne de vente.
 */
class FinishRepair
{
    use ChecksCashEntry, DecidesAfterSale;

    public static function allowed(User $actor, AfterSale $afterSale, ?CashPlace $place = null): bool
    {
        return self::canDecide($actor, $afterSale)
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && $afterSale->status === AfterSaleStatus::EnReparation;
    }

    public function handle(User $actor, AfterSale $afterSale, mixed $cost, ?CashPlace $place, ?CashBucket $bucket, ?string $reference): AfterSale
    {
        if (! self::canDecide($actor, $afterSale) || ($place === CashPlace::Coffre && ! $actor->can('caisse.coffre'))) {
            throw new AuthorizationException;
        }

        if (! is_numeric($cost) || (int) $cost != $cost || (int) $cost < 0) {
            throw new StockRuleViolation(['repair_cost' => 'Le coût doit être un nombre entier de FCFA, 0 ou plus.']);
        }
        $cost = (int) $cost;

        if ($cost > 0) {
            if ($place === null) {
                throw new StockRuleViolation(['place' => "Choisissez où prendre l'argent de la réparation."]);
            }
            if ($bucket === null) {
                throw new StockRuleViolation(['bucket' => 'Choisissez espèces ou le réseau mobile money.']);
            }
            $reference = $this->referenceFor($bucket, $reference);
        }

        return DB::transaction(function () use ($actor, $afterSale, $cost, $place, $bucket, $reference) {
            $afterSale = $this->lockAfterSale($afterSale, AfterSaleStatus::EnReparation);

            if ($cost > 0) {
                Cash::write(
                    $afterSale->shop_id, $place, $bucket, -$cost, CashMovementType::ReparationSav,
                    $actor, $afterSale, "SAV n° {$afterSale->number} – réparation", $reference,
                );
            }

            $afterSale->repair_cost = $cost;
            $afterSale->status = AfterSaleStatus::Termine;
            $afterSale->closed_by = $actor->id;
            $afterSale->closed_at = now();
            $afterSale->save();

            $this->logAfterSale($actor, $afterSale, 'Réparation terminée', [
                'status_before' => AfterSaleStatus::EnReparation->value, 'status_after' => $afterSale->status->value,
                'repair_cost' => $cost, 'place' => $place?->value, 'bucket' => $cost > 0 ? $bucket->value : null,
            ]);

            return $afterSale;
        });
    }
}
