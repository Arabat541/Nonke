<?php

namespace Tests\Feature\Concerns;

use App\Actions\Credits\RecordCredit;
use App\Actions\Credits\RecordCreditPayment;
use App\Actions\Credits\SignCredit;
use App\Models\CreditPayment;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Models\Device;
use App\Models\Installment;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Str;

/** Crédits : téléphone à 150 000 F, acompte 60 000 F, trois mensualités de 30 000 F. */
trait BuildsCredits
{
    use BuildsTradeIns;

    protected function identify(Shop $shop, ?Customer $customer = null): CustomerIdentity
    {
        $customer ??= $this->customer;
        $customer->update(['address' => 'Quartier Commerce']);

        return CustomerIdentity::create([
            'shop_id' => $shop->id, 'customer_id' => $customer->id, 'type' => 'cni', 'number' => 'CI-0001', 'issued_on' => '2022-01-10',
            'expires_on' => '2032-01-09', 'photo_path' => "boutiques/{$shop->id}/identites/x.jpg", 'user_id' => $this->patron->id,
        ]);
    }

    protected function creditDevice(Shop $shop, array $attributes = []): Device
    {
        return $this->deviceIn($shop, $attributes + ['sale_price' => 150000, 'acquisition_cost' => 100000]);
    }

    /** @return array<string, mixed> */
    protected function creditData(Device $device, array $overrides = []): array
    {
        return $overrides + [
            'shop_id' => $device->shop_id, 'idempotency_key' => (string) Str::uuid(), 'customer_id' => $this->customer->id,
            'imei' => $device->imei, 'accessories' => [], 'discount' => 0, 'warranty_days' => 90,
            'deposit' => 60000, 'rhythm' => 'mensuel', 'installment_amount' => 30000,
            'reference_name' => 'Awa Koné', 'reference_phone' => '0505050505', 'reference_link' => 'Sœur',
        ];
    }

    protected function prepareCredit(Device $device, array $overrides = [], ?User $actor = null): CreditPlan
    {
        $actor ??= $device->shop_id === $this->a->id ? $this->vendeurA : $this->vendeurB;
        $this->actAs($actor);

        return app(RecordCredit::class)->handle($actor, $this->creditData($device, $overrides));
    }

    protected function signCredit(CreditPlan $plan, ?User $actor = null): CreditPlan
    {
        $actor ??= $plan->shop_id === $this->a->id ? $this->vendeurA : $this->vendeurB;
        $this->actAs($actor);

        return app(SignCredit::class)->handle($actor, $plan, $this->cash($plan->deposit), ["boutiques/{$plan->shop_id}/contrats/x.jpg"]);
    }

    /** Crédit signé d'un appareil neuf de la boutique, client identifié. */
    protected function credit(Shop $shop, array $overrides = []): CreditPlan
    {
        $this->identify($shop);

        return $this->signCredit($this->prepareCredit($this->creditDevice($shop), $overrides));
    }

    protected function payCredit(CreditPlan $plan, int $amount, ?User $actor = null): CreditPayment
    {
        $actor ??= $plan->shop_id === $this->a->id ? $this->vendeurA : $this->vendeurB;
        $this->actAs($actor);

        return app(RecordCreditPayment::class)->handle($actor, $plan, $amount, $this->cash($amount), (string) Str::uuid());
    }

    /** Sommes gardées et lignes d'origine d'accord, et chaque paiement avec sa ligne de caisse. */
    protected function assertCreditsHold(): void
    {
        foreach (Installment::withoutGlobalScopes()->get() as $installment) {
            $this->assertSame((int) $installment->allocations()->sum('principal'), $installment->paid_amount);
            $this->assertSame((int) $installment->allocations()->sum('penalty'), $installment->penalty_paid);
        }
        foreach (CreditPlan::withoutGlobalScopes()->whereNotNull('signed_at')->get() as $plan) {
            $this->assertSame($plan->sale->total - $plan->deposit, (int) $plan->installments()->withoutGlobalScopes()->sum('amount'));
        }
        foreach (CreditPayment::withoutGlobalScopes()->get() as $payment) {
            $this->assertSame($payment->amount, $payment->principal + $payment->penalty);
            $this->assertSame($payment->principal, (int) $payment->allocations()->sum('principal'));
            $this->assertSame(abs($payment->amount), (int) $payment->payments()->withoutGlobalScopes()->sum('amount'));
        }
        $this->assertPaymentsMatchCash();
    }
}
