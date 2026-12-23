<?php

namespace App\Actions\AfterSales;

use App\Actions\AfterSales\Concerns\DecidesAfterSale;
use App\Actions\AfterSales\Concerns\ReturnsDevice;
use App\Actions\Credits\Concerns\WritesCredit;
use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\PaymentKind;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\Device;
use App\Models\Payment;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Cash;
use App\Support\Imei;
use App\Support\PaymentParts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Échange : le client repart avec un appareil vendable de la boutique, au moins aussi cher que celui qu'il rend
 * (prix catalogue, la remise d'origine n'est pas reprise) ; il paie la différence (complément) dans le tiroir.
 * Dans un troc, un remplaçant identique se donne sans complément, quel que soit son prix.
 * Dans un crédit, le contrat et ses échéances ne changent pas : ils suivent le remplaçant.
 * L'appareil rendu revient en stock « à réparer ». Jamais un remplaçant moins cher : sinon, remboursement.
 *
 * Le double envoi est sans effet : le statut du SAV est relu sous son verrou ($idempotencyKey, jeton du
 * formulaire, n'a pas de colonne à lui ; le statut « terminé » suffit à refuser le second envoi).
 */
class ExchangeDevice
{
    use DecidesAfterSale, ReturnsDevice, WritesCredit;

    public static function allowed(User $actor, AfterSale $afterSale): bool
    {
        return self::canDecide($actor, $afterSale) && $afterSale->status === AfterSaleStatus::Ouvert;
    }

    /** @param  list<array<string, mixed>>  $payments  parts du complément (somme exacte) */
    public function handle(User $actor, AfterSale $afterSale, string $imei, array $payments, string $idempotencyKey): AfterSale
    {
        if (! self::canDecide($actor, $afterSale)) {
            throw new AuthorizationException;
        }

        $this->normalizedImei($imei);

        return DB::transaction(function () use ($actor, $afterSale, $imei, $payments) {
            $afterSale = $this->lockAfterSale($afterSale, AfterSaleStatus::Ouvert);
            $plan = $afterSale->sale->isCredit() ? $this->lockPlan($afterSale->sale->creditPlan) : null;
            $returned = $this->lockReturnedDevice($afterSale);
            [$replacement, $complement] = $this->quote($afterSale, $imei);
            $parts = PaymentParts::check($complement, $payments);

            foreach ($parts as $part) {
                $payment = Payment::create([
                    'shop_id' => $afterSale->shop_id,
                    'sale_id' => null,
                    'after_sale_id' => $afterSale->id,
                    'kind' => PaymentKind::Encaissement,
                    'method' => $part['method'],
                    'network' => $part['network'],
                    'reference' => $part['reference'],
                    'amount' => $part['amount'],
                    'user_id' => $actor->id,
                ]);
                Cash::recordPayment($payment, CashPlace::Tiroir, CashMovementType::ComplementSav);
            }

            $returnedLog = $this->takeBack($actor, $afterSale, $returned);

            $replacementStatus = $replacement->status;
            $replacement->status = DeviceStatus::Vendu;
            $replacement->save();
            StockMovement::create([
                'shop_id' => $afterSale->shop_id,
                'item_type' => $replacement->getMorphClass(),
                'item_id' => $replacement->id,
                'type' => MovementType::Sav,
                'quantity' => -1,
                'unit_cost' => $replacement->costPrice(),
                'reason' => "Échange SAV n° {$afterSale->number}",
                'document_type' => $afterSale->getMorphClass(),
                'document_id' => $afterSale->id,
                'user_id' => $actor->id,
            ]);

            $plan?->update(['device_id' => $replacement->id]);
            $this->markLineReturned($afterSale);

            $afterSale->status = AfterSaleStatus::Termine;
            $afterSale->decision = AfterSaleDecision::Echange;
            $afterSale->decided_by = $actor->id;
            $afterSale->decided_at = now();
            $afterSale->replacement_device_id = $replacement->id;
            $afterSale->replacement_price = $replacement->sale_price;
            $afterSale->replacement_cost = $replacement->costPrice();
            $afterSale->replacement_condition = $replacement->condition;
            $afterSale->replacement_purchase_id = $replacement->purchase_id;
            $afterSale->complement = $complement;
            $afterSale->closed_by = $actor->id;
            $afterSale->closed_at = now();
            $afterSale->save();

            $this->logAfterSale($actor, $afterSale, 'Appareil échangé', [
                'status_before' => AfterSaleStatus::Ouvert->value, 'status_after' => $afterSale->status->value,
                'returned' => $returnedLog,
                'replacement' => [
                    'imei' => $replacement->imei, 'status_before' => $replacementStatus->value, 'status_after' => DeviceStatus::Vendu->value,
                    'price' => $replacement->sale_price, 'cost' => $replacement->costPrice(),
                ],
                'complement' => $complement,
            ]);

            return $afterSale;
        });
    }

    /**
     * Remplaçant et complément pour un IMEI, sans rien écrire (aperçu de l'écran, puis contrôle sous verrou dans
     * handle()). Refus en StockRuleViolation sur `imei`.
     *
     * @return array{0: Device, 1: int}
     */
    public function quote(AfterSale $afterSale, string $imei): array
    {
        $replacement = $this->lockReplacement($afterSale, $this->normalizedImei($imei));

        $isTradeIn = $afterSale->sale->isTradeIn();
        if ($isTradeIn && $afterSale->isIdentical($replacement)) {
            return [$replacement, 0];
        }

        $floor = $afterSale->exchangeFloor();
        if ($replacement->sale_price < $floor) {
            throw new StockRuleViolation(['imei' => 'Le remplaçant doit coûter au moins '.fcfa($floor).($isTradeIn ? ", ou être identique à l'appareil rendu (modèle, capacité, état)." : '. Sinon, remboursez le client.')]);
        }

        return [$replacement, $replacement->sale_price - $floor];
    }

    private function normalizedImei(string $imei): string
    {
        $imei = Imei::normalize($imei);
        if (! Imei::isWellFormed($imei)) {
            throw new StockRuleViolation(['imei' => "L'IMEI doit compter 15 chiffres."]);
        }

        return $imei;
    }

    /** Remplaçant : un appareil vendable de la boutique du SAV, avec un prix. Jamais le nom d'une autre boutique. */
    private function lockReplacement(AfterSale $afterSale, string $imei): Device
    {
        $device = Device::withoutGlobalScope('shop')
            ->where('shop_id', $afterSale->shop_id)->where('imei', $imei)->lockForUpdate()->first();

        if (! $device) {
            throw new StockRuleViolation(['imei' => 'IMEI introuvable dans le stock de cette boutique.']);
        }
        if (! in_array($device->status, DeviceStatus::sellable(), true)) {
            throw new StockRuleViolation(['imei' => 'Cet appareil est « '.$device->status->label().' » : il ne peut pas servir de remplaçant.']);
        }
        if ($device->sale_price === null) {
            throw new StockRuleViolation(['imei' => $device->isNew()
                ? "Prix à enregistrer par le patron avant l'échange."
                : "Prix de vente à enregistrer avant l'échange."]);
        }

        return $device;
    }
}
