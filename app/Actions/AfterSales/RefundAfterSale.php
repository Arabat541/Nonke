<?php

namespace App\Actions\AfterSales;

use App\Actions\AfterSales\Concerns\DecidesAfterSale;
use App\Actions\AfterSales\Concerns\ReturnsDevice;
use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\TradeIns\Concerns\MovesTradedDevice;
use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Enums\PaymentKind;
use App\Models\AfterSale;
use App\Models\Payment;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Remboursement intégral : ce que le client a payé pour l'appareil (remise déduite, plus les compléments d'un
 * remplaçant), jamais saisi à la main ; pris dans le tiroir ou le coffre (règle du solde). L'appareil revient en
 * stock « à réparer » ; les autres lignes de la vente restent vendues.
 *
 * Crédit : on rend ce qui a été versé sur le prix, moins les accessoires gardés ; les échéances restantes ne sont plus dues.
 *
 * Troc : on rend l'ancien téléphone avec le complément, seulement s'il est encore en boutique ; sinon aucun argent ne sort.
 */
class RefundAfterSale
{
    use ChecksCashEntry, DecidesAfterSale, MovesTradedDevice, ReturnsDevice, WritesCredit;

    public static function allowed(User $actor, AfterSale $afterSale, ?CashPlace $place = null): bool
    {
        return self::canDecide($actor, $afterSale)
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && $afterSale->status === AfterSaleStatus::Ouvert;
    }

    public function handle(User $actor, AfterSale $afterSale, CashPlace $place, CashBucket $bucket, ?string $reference): AfterSale
    {
        if (! self::canDecide($actor, $afterSale) || ($place === CashPlace::Coffre && ! $actor->can('caisse.coffre'))) {
            throw new AuthorizationException;
        }

        $reference = $this->referenceFor($bucket, $reference);

        return DB::transaction(function () use ($actor, $afterSale, $place, $bucket, $reference) {
            $afterSale = $this->lockAfterSale($afterSale, AfterSaleStatus::Ouvert);
            $plan = $afterSale->sale->isCredit() ? $this->lockPlan($afterSale->sale->creditPlan) : null;
            $returned = $this->lockReturnedDevice($afterSale);

            $givenBack = $afterSale->sale->isTradeIn()
                ? $this->giveBackTraded($actor, $afterSale->sale, 'after_sale', "SAV n° {$afterSale->number}") : null;

            $amount = $afterSale->refundableAmount();

            // Ligne offerte, ou crédit qui a payé moins que ses accessoires : rien à rendre, l'appareil revient quand même en stock.
            if ($amount > 0) {
                $payment = Payment::create([
                    'shop_id' => $afterSale->shop_id,
                    'sale_id' => $afterSale->sale_id,
                    'after_sale_id' => $afterSale->id,
                    'kind' => PaymentKind::Remboursement,
                    'method' => $bucket->method(),
                    'network' => $bucket->network(),
                    'reference' => $reference,
                    'amount' => $amount,
                    'user_id' => $actor->id,
                ]);
                Cash::recordPayment($payment, $place);
            }

            $returnedLog = $this->takeBack($actor, $afterSale, $returned);
            $this->markLineReturned($afterSale);

            $afterSale->status = AfterSaleStatus::Termine;
            $afterSale->decision = AfterSaleDecision::Remboursement;
            $afterSale->decided_by = $actor->id;
            $afterSale->decided_at = now();
            $afterSale->refund_amount = $amount;
            $afterSale->closed_by = $actor->id;
            $afterSale->closed_at = now();
            $afterSale->save();

            if ($plan) {
                $this->endCredit($actor, $plan, CreditState::Rembourse, ['amount' => $amount]);
            }

            $this->logAfterSale($actor, $afterSale, $givenBack ? 'Ancien téléphone rendu au client' : 'SAV remboursé', [
                ...($givenBack ? ['traded_imei' => $givenBack->imei] : []),
                'status_before' => AfterSaleStatus::Ouvert->value, 'status_after' => $afterSale->status->value,
                'returned' => $returnedLog, 'amount' => $amount, 'place' => $place->value, 'bucket' => $bucket->value,
            ]);

            return $afterSale;
        });
    }
}
