<?php

namespace App\Actions\Credits;

use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPlan;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Contrat signé et photographié, acompte encaissé, téléphone remis, en une transaction. Un double envoi n'écrit rien.
 *
 * Si le client est devenu en retard depuis la préparation, rien n'est encaissé : le crédit repart en attente du patron et
 * revient non signé (signed_at vide), ce que l'écran doit dire.
 */
class SignCredit
{
    use WritesCredit, WritesSaleStock;

    public const MAX_PHOTOS = 6;

    public static function allowed(User $actor, CreditPlan $plan): bool
    {
        return RecordCredit::allowed($actor, $plan->shop_id) && $plan->awaitsSignature();
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @param  list<string>  $photoPaths  photos déjà enregistrées sur le disque privé
     */
    public function handle(User $actor, CreditPlan $plan, array $payments, array $photoPaths): CreditPlan
    {
        if (! RecordCredit::allowed($actor, $plan->shop_id)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $plan, $payments, $photoPaths) {
            $this->lockShop($plan->shop_id);
            $sale = $this->lockSale($plan->sale);
            $plan = $this->lockPlan($plan)->setRelation('sale', $sale);

            if ($plan->signed_at !== null) {
                return $plan;
            }
            if (! $plan->awaitsSignature()) {
                throw new StockRuleViolation(['credit' => "Ce crédit n'est pas prêt à être signé."]);
            }
            if (! $plan->isContractOfToday()) {
                throw new StockRuleViolation(['credit' => 'Ce contrat date du '.$plan->issued_on->format('d/m/Y').' : refaites-le avec la date du jour avant de le signer.']);
            }
            if ($plan->patron_approved_at === null && $sale->customer->isLateAnywhere()) {
                $plan->needs_patron = true;
                $this->advance($sale, $plan);
                $this->logCredit($actor, $plan, 'Crédit renvoyé au patron : client en retard');

                return $plan;
            }
            if ($photoPaths === [] || count($photoPaths) > self::MAX_PHOTOS) {
                throw new StockRuleViolation(['photos' => 'Ajoutez la photo du contrat signé ('.self::MAX_PHOTOS.' images au plus).']);
            }
            $parts = $this->checkPayments($plan->deposit, $payments);

            $this->handOver($sale);

            $sale->status = SaleStatus::Payee;
            $sale->paid_at = now();
            $sale->save();
            $this->assignNumber($sale);
            $this->writePayments($actor, $sale, $parts, PaymentKind::Encaissement, CashPlace::Tiroir, CashMovementType::Acompte);

            $plan->state = CreditState::EnCours;
            $plan->signed_at = now();
            $plan->signed_by = $actor->id;
            $plan->signed_photos = array_values($photoPaths);
            $plan->save();
            $this->logCredit($actor, $plan, 'Contrat de crédit signé', ['total' => $sale->total, 'deposit' => $plan->deposit]);

            return $plan;
        });
    }
}
