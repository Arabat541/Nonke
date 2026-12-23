<?php

namespace App\Actions\Credits\Concerns;

use App\Enums\CreditRhythm;
use App\Enums\CreditState;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditAllocation;
use App\Models\CreditPayment;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Models\Installment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Support\CreditContract;
use App\Support\CreditSchedule;
use App\Support\Phone;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Écritures communes aux actions de crédit. À appeler dans une transaction, sous les verrous boutique puis vente :
 * lockPlan() vient ensuite, puis les échéances et les appareils.
 */
trait WritesCredit
{
    protected static function inShop(User $actor, int $shopId): bool
    {
        return $actor->isPatron() || $actor->shop_id === $shopId;
    }

    protected function lockPlan(CreditPlan $plan): CreditPlan
    {
        return CreditPlan::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($plan->id);
    }

    /**
     * Acompte, rythme, montant et personne de référence contrôlés pour ce total, à la date du jour.
     *
     * @return array{deposit: int, rhythm: CreditRhythm, installment_amount: int, reference_name: string, reference_phone: string, reference_link: string}
     */
    protected function checkTerms(array $data, int $total, Customer $customer): array
    {
        $reference = [
            'reference_name' => trim((string) ($data['reference_name'] ?? '')),
            'reference_phone' => Phone::normalize((string) ($data['reference_phone'] ?? '')),
            'reference_link' => trim((string) ($data['reference_link'] ?? '')),
        ];
        if ($reference['reference_name'] === '') {
            throw new StockRuleViolation(['reference_name' => 'Indiquez le nom de la personne de référence.']);
        }
        if (! preg_match('/^\d{10}$/', $reference['reference_phone'])) {
            throw new StockRuleViolation(['reference_phone' => 'Le numéro de la personne de référence doit compter 10 chiffres.']);
        }
        if ($reference['reference_phone'] === $customer->phone) {
            throw new StockRuleViolation(['reference_phone' => "C'est le numéro du client : indiquez celui d'une autre personne."]);
        }
        if ($reference['reference_link'] === '') {
            throw new StockRuleViolation(['reference_link' => 'Indiquez son lien avec le client.']);
        }

        $rhythm = CreditRhythm::tryFrom((string) ($data['rhythm'] ?? ''));
        if (! $rhythm) {
            throw new StockRuleViolation(['rhythm' => 'Choisissez le rythme de paiement.']);
        }

        $deposit = (int) ($data['deposit'] ?? 0);
        $minimum = CreditPlan::minimumDeposit($total);
        if ($deposit < max($minimum, 0)) {
            throw new StockRuleViolation(['deposit' => 'L\'acompte doit être au moins de '.fcfa($minimum).'.']);
        }
        if ($deposit >= $total) {
            throw new StockRuleViolation(['deposit' => 'L\'acompte couvre tout le prix : faites une vente au comptant.']);
        }

        $balance = $total - $deposit;
        $amount = (int) ($data['installment_amount'] ?? 0);
        $dates = $this->scheduleDates($rhythm);
        if ($dates === []) {
            throw new StockRuleViolation(['rhythm' => 'Aucune échéance possible à ce rythme dans la durée permise.']);
        }
        $least = CreditSchedule::minimum($balance, count($dates));
        if ($amount < $least) {
            throw new StockRuleViolation(['installment_amount' => 'Le montant par échéance doit être au moins de '.fcfa($least).'.']);
        }
        if ($amount > $balance) {
            throw new StockRuleViolation(['installment_amount' => 'Le montant par échéance dépasse le reste à payer ('.fcfa($balance).').']);
        }

        return ['deposit' => $deposit, 'rhythm' => $rhythm, 'installment_amount' => $amount] + $reference;
    }

    /** Dernière pièce d'identité prise par cette boutique ; l'adresse et la pièce sont obligatoires pour un crédit. */
    protected function checkIdentity(Customer $customer, int $shopId): CustomerIdentity
    {
        if (trim((string) $customer->address) === '') {
            throw new StockRuleViolation(['customer_id' => "L'adresse du client est obligatoire pour un crédit."]);
        }

        $identity = CustomerIdentity::withoutGlobalScope('shop')
            ->where('shop_id', $shopId)->where('customer_id', $customer->id)->latest('id')->first();
        if (! $identity) {
            throw new StockRuleViolation(['customer_id' => "Ajoutez la pièce d'identité du client, avec sa photo."]);
        }

        return $identity;
    }

    /** Statut selon les accords qui manquent ; quand il n'en manque aucun, le contrat du jour est établi. */
    protected function advance(Sale $sale, CreditPlan $plan): void
    {
        $plan->setRelation('sale', $sale);
        $sale->status = SaleStatus::EnAttente;

        if ($plan->awaitsDiscount() || $plan->awaitsPatron()) {
            $sale->save();
            $this->dropContract($plan);

            return;
        }

        $sale->status = SaleStatus::AEncaisser;
        $sale->save();
        $this->issueContract($sale, $plan);
    }

    /** Un contrat en attente d'accord ne s'imprime pas : seul son numéro reste. */
    protected function dropContract(CreditPlan $plan): void
    {
        Installment::withoutGlobalScope('shop')->where('credit_plan_id', $plan->id)->delete();
        $plan->unsetRelation('installments');
        $plan->issued_on = null;
        $plan->contract = null;
        $plan->save();
    }

    /** Échéancier compté d'aujourd'hui, barème et délais copiés, valeurs du contrat figées. */
    private function issueContract(Sale $sale, CreditPlan $plan): void
    {
        $settings = app(Settings::class);
        $shop = Shop::findOrFail($plan->shop_id);
        $balance = $sale->total - $plan->deposit;
        $dates = $this->scheduleDates($plan->rhythm);
        // Une remise au jour peut compter moins de dates (février) : le montant suit alors le nouveau minimum.
        $plan->installment_amount = max($plan->installment_amount, CreditSchedule::minimum($balance, count($dates)));

        $this->dropContract($plan);
        foreach (CreditSchedule::build($balance, $plan->installment_amount, $dates) as $index => $line) {
            Installment::create(['shop_id' => $plan->shop_id, 'credit_plan_id' => $plan->id, 'position' => $index + 1] + $line);
        }

        $plan->number ??= $this->nextCreditNumber($shop, CreditPlan::class, 'C', 4);
        $plan->issued_on = today();
        $plan->withdrawal_ends_on = today()->addDays((int) $settings->get('credit_retractation_jours'));
        $plan->penalty_type = $settings->get('penalite_type');
        $plan->penalty_value = $settings->get('penalite_valeur');
        $plan->penalty_rhythm = $settings->get('penalite_rythme');
        $plan->penalty_grace_days = $settings->get('penalite_grace_jours');
        $plan->penalty_cap = $settings->get('penalite_plafond');
        $plan->default_days = $settings->get('credit_defaut_jours');
        $plan->notice_days = $settings->get('credit_mise_en_demeure_jours');
        $plan->template_version = CreditContract::VERSION;
        $plan->contract = CreditContract::snapshot($shop, $sale, $plan, $settings);
        $plan->save();
    }

    /** @return list<CarbonImmutable> */
    private function scheduleDates(CreditRhythm $rhythm): array
    {
        $settings = app(Settings::class);

        return CreditSchedule::dates(today()->toImmutable(), $rhythm, (int) $settings->get('credit_duree_max_mois'), (int) $settings->get('credit_retractation_jours'));
    }

    /** Échéances verrouillées, posées sur le crédit : ses montants se calculent sur ces lignes fraîches. @return Collection<int, Installment> */
    protected function lockInstallments(CreditPlan $plan): Collection
    {
        $installments = Installment::withoutGlobalScope('shop')->where('credit_plan_id', $plan->id)
            ->orderBy('position')->lockForUpdate()->get()->load('allocations');
        $plan->setRelation('installments', $installments);

        return $installments;
    }

    /** Part d'un paiement (négative pour une annulation), et les sommes gardées sur l'échéance. */
    protected function allocate(CreditPayment $payment, Installment $installment, string $paidOn, int $principal, int $penalty): void
    {
        CreditAllocation::create([
            'credit_payment_id' => $payment->id, 'installment_id' => $installment->id, 'paid_on' => $paidOn,
            'principal' => $principal, 'penalty' => $penalty,
        ]);
        $installment->paid_amount += $principal;
        $installment->penalty_paid += $penalty;
        $installment->save();
        $installment->unsetRelation('allocations');
    }

    /** Fin d'un crédit : les échéances restantes ne sont plus dues. */
    protected function endCredit(User $actor, CreditPlan $plan, CreditState $state, array $properties = []): void
    {
        $plan->state = $state;
        $plan->closed_at = now();
        $plan->save();

        $this->logCredit($actor, $plan, 'Crédit '.mb_strtolower($state->label()), $properties);
    }

    /** Suite du plus grand numéro de la boutique, sous son verrou : ABG-C0001 (contrat), ABG-E00001 (paiement). */
    protected function nextCreditNumber(Shop $shop, string $model, string $letter, int $digits): string
    {
        $max = (int) $model::withoutGlobalScopes()->where('shop_id', $shop->id)->whereNotNull('number')
            ->max(DB::raw("CAST(SUBSTRING_INDEX(number, '-{$letter}', -1) AS UNSIGNED)"));

        return sprintf("%s-{$letter}%0{$digits}d", $shop->receipt_prefix, $max + 1);
    }

    protected function logCredit(User $actor, CreditPlan $plan, string $description, array $properties = []): void
    {
        activity('credit')
            ->performedOn($plan)
            ->causedBy($actor)
            ->withProperties(['number' => $plan->displayNumber()] + $properties)
            ->tap(fn ($activity) => $activity->shop_id = $plan->shop_id)
            ->log($description);
    }
}
