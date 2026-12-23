<?php

namespace App\Support;

use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\PaymentKind;
use App\Exceptions\StockRuleViolation;
use App\Models\CashClosing;
use App\Models\CashMovement;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Registre de caisse : soldes par lieu et par poche, et seule porte d'écriture des lignes.
 *
 * À appeler dans une transaction qui a d'abord verrouillé la ligne de la boutique
 * (Shop::whereKey($id)->lockForUpdate()) : c'est ce verrou qui rend la règle du solde sûre.
 */
class Cash
{
    /**
     * Solde de chaque poche d'un lieu (toutes les poches, 0 par défaut), éventuellement après une ligne donnée
     * et/ou jusqu'à une ligne donnée (incluse).
     *
     * @return array<string, int>
     */
    public static function balances(int $shopId, CashPlace $place, ?int $afterId = null, ?int $upToId = null): array
    {
        $balances = array_fill_keys(array_column(CashBucket::cases(), 'value'), 0);

        $rows = CashMovement::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->where('place', $place)
            ->when($afterId !== null, fn ($query) => $query->where('id', '>', $afterId))
            ->when($upToId !== null, fn ($query) => $query->where('id', '<=', $upToId))
            ->groupBy('method', 'network')
            ->selectRaw('method, network, SUM(amount) AS total')
            ->get();

        foreach ($rows as $row) {
            $balances[$row->bucket->value] += (int) $row->total;
        }

        return $balances;
    }

    /**
     * Argent disponible pour une sortie dans une poche d'un lieu. Pendant une clôture non terminée, l'argent compté
     * du tiroir est réservé au coffre : seules comptent les lignes du tiroir arrivées après le repère du comptage.
     */
    public static function available(int $shopId, CashPlace $place, CashBucket $bucket): int
    {
        $mark = $place === CashPlace::Tiroir ? CashClosing::open($shopId)?->movement_mark : null;

        return self::balances($shopId, $place, $mark)[$bucket->value];
    }

    /**
     * Écrit une ligne. Une sortie (montant négatif) qui ferait passer la poche sous 0 est refusée, sauf pour
     * les écarts, les ajustements et le versement au coffre d'une clôture (CashMovementType::bypassesBalance). Le solde est relu ici, sous le verrou de la boutique pris par l'appelant.
     */
    public static function write(
        int $shopId,
        CashPlace $place,
        CashBucket $bucket,
        int $amount,
        CashMovementType $type,
        ?User $actor,
        ?Model $source = null,
        ?string $reason = null,
        ?string $reference = null,
        ?string $idempotencyKey = null,
    ): CashMovement {
        if ($amount === 0) {
            throw new StockRuleViolation(['amount' => 'Le montant doit être différent de 0.']);
        }

        if ($amount < 0 && ! $type->bypassesBalance()) {
            $available = self::available($shopId, $place, $bucket);

            if ($available + $amount < 0) {
                throw new StockRuleViolation(['amount' => self::shortMessage($available, $place, $bucket)]);
            }
        }

        return CashMovement::create([
            'shop_id' => $shopId,
            'place' => $place,
            'method' => $bucket->method(),
            'network' => $bucket->network(),
            'reference' => $reference,
            'amount' => $amount,
            'type' => $type,
            'reason' => $reason,
            'source_type' => $source?->getMorphClass(),
            'source_id' => $source?->getKey(),
            'user_id' => $actor?->id,
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    /** Ligne de caisse d'un paiement : encaissement → +montant (Vente par défaut), remboursement → −montant. */
    public static function recordPayment(Payment $payment, CashPlace $place, ?CashMovementType $type = null): CashMovement
    {
        $refund = $payment->kind === PaymentKind::Remboursement;

        return self::write(
            $payment->shop_id,
            $place,
            CashBucket::of($payment->method, $payment->network),
            $refund ? -$payment->amount : $payment->amount,
            $type ?? ($refund ? CashMovementType::Remboursement : CashMovementType::Vente),
            $payment->user,
            $payment,
            null,
            $payment->reference,
        );
    }

    private static function shortMessage(int $available, CashPlace $place, CashBucket $bucket): string
    {
        $pocket = $bucket === CashBucket::Especes ? 'espèces' : $bucket->label();
        $start = "Il n'y a que ".fcfa(max($available, 0))." en {$pocket} dans le ".mb_strtolower($place->label()).'.';

        return $place === CashPlace::Tiroir
            ? $start." Prenez-les dans le coffre ou passez de l'argent du coffre au tiroir."
            : $start;
    }
}
