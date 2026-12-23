<?php

namespace Tests\Feature\Concerns;

use App\Actions\TradeIns\RecordTradeIn;
use App\Models\CashMovement;
use App\Models\DeductionRule;
use App\Models\Device;
use App\Models\Payment;
use App\Models\PhoneModel;
use App\Models\Sale;
use App\Models\User;
use App\Support\TradeInForm;
use Illuminate\Support\Str;

/** Trocs : téléphone cédé à 150 000 F, ancien téléphone sans défaut, valeur de départ 100 000 F. */
trait BuildsTradeIns
{
    use BuildsCash;

    /** @param  array<string, array<string, int>>  $amounts */
    protected function deductions(array $amounts): void
    {
        foreach ($amounts as $point => $answers) {
            foreach ($answers as $answer => $amount) {
                DeductionRule::updateOrCreate(['point' => $point, 'answer' => $answer], ['amount' => $amount]);
            }
        }
    }

    /** Formulaire d'état sans défaut ni blocage, sauf $changes. @return array<string, ?string> */
    protected function answers(array $changes = []): array
    {
        return $changes
            + array_fill_keys(array_keys(TradeInForm::points()), 'correct')
            + array_fill_keys(array_keys(TradeInForm::BLOCKING), 'oui');
    }

    /** @return list<array<string, mixed>> */
    protected function cash(int $amount): array
    {
        return $amount > 0 ? [['method' => 'especes', 'amount' => $amount]] : [];
    }

    /** Données d'un troc ; $trade remplace les champs de la reprise. @return array<string, mixed> */
    protected function tradeData(Device $device, array $trade = [], array $overrides = []): array
    {
        $trade += [
            'phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => '356938035643809', 'storage' => '64 Go', 'color' => 'Noir',
            'starting_value' => 100000, 'answers' => $this->answers(), 'declared' => true, 'suggested_price' => 100000, 'final_price' => 100000,
        ];

        return $overrides + [
            'shop_id' => $device->shop_id, 'idempotency_key' => (string) Str::uuid(), 'customer_id' => $this->customer->id,
            'warranty_days' => 90, 'imei' => $device->imei, 'trade' => $trade,
            'payments' => $this->cash($device->sale_price - (int) $trade['final_price']),
        ];
    }

    protected function trade(Device $device, array $trade = [], array $overrides = [], ?User $actor = null): Sale
    {
        $actor ??= $this->vendeurA;
        $this->actAs($actor);

        return app(RecordTradeIn::class)->handle($actor, $this->tradeData($device, $trade, $overrides));
    }

    protected function deviceByImei(string $imei): ?Device
    {
        return Device::withoutGlobalScopes()->where('imei', $imei)->first();
    }

    /** Chaque paiement a exactement une ligne de caisse de même montant signé. */
    protected function assertPaymentsMatchCash(): void
    {
        foreach (Payment::withoutGlobalScopes()->get() as $payment) {
            $line = CashMovement::withoutGlobalScopes()->where('source_type', 'payment')->where('source_id', $payment->id)->sole();
            $this->assertSame($payment->kind->value === 'encaissement' ? $payment->amount : -$payment->amount, $line->amount);
        }
        $this->assertQuantitiesMatchMovements();
    }
}
