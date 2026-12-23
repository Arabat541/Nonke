<?php

namespace App\Actions\Sales;

use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Actions\TradeIns\Concerns\MovesTradedDevice;
use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\CreditState;
use App\Enums\MobileNetwork;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Annule une vente payée : les lignes non rendues en SAV reviennent en stock, et le client récupère le net de ce
 * qu'il a payé, poche par poche (encaissé − déjà remboursé, par exemple par un SAV), pris dans le tiroir ou le coffre.
 * Refusée tant qu'un SAV de la vente est en cours, ou après un échange.
 *
 * Troc : l'ancien téléphone est rendu avec le complément. S'il n'est plus en boutique, l'annulation est refusée : aucun
 * argent ne sort, le client prend un autre téléphone (OpenAfterSale::warrantyWaived).
 *
 * Crédit : tout ce qui a été versé est rendu, pénalités comprises, et les échéances restantes ne sont plus dues.
 */
class CancelSale
{
    use MovesTradedDevice, WritesCredit, WritesSaleStock;

    /** État d'un crédit après cette action. */
    protected const CREDIT_END = CreditState::Annule;

    public static function allowed(User $actor, Sale $sale, ?CashPlace $place = null): bool
    {
        return $actor->can('ventes.annuler')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && $sale->status === SaleStatus::Payee;
    }

    public function handle(User $actor, Sale $sale, string $reason, CashPlace $place = CashPlace::Tiroir): Sale
    {
        if (! static::allowed($actor, $sale, $place)) {
            throw new AuthorizationException;
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new StockRuleViolation(['reason' => 'Le motif est obligatoire.']);
        }
        if (mb_strlen($reason) > 255) {
            throw new StockRuleViolation(['reason' => 'Le motif ne doit pas dépasser 255 caractères.']);
        }

        return DB::transaction(function () use ($actor, $sale, $reason, $place) {
            $this->lockShop($sale->shop_id);
            $sale = $this->lockSale($sale);

            if ($sale->status !== SaleStatus::Payee) {
                throw new StockRuleViolation(['sale' => 'Cette vente ne peut plus être annulée.']);
            }
            $this->ensureNoAfterSaleBlocks($sale);

            // Déjà rendu par un SAV : plus rien à rendre ici.
            $givenBack = $sale->isTradeIn() && $sale->tradeIn->returned_at === null
                ? $this->giveBackTraded($actor, $sale, 'sale', $reason) : null;

            // Le crédit se verrouille avant les appareils.
            if ($sale->isCredit()) {
                $this->endCredit($actor, $this->lockPlan($sale->creditPlan), static::CREDIT_END, ['reason' => $reason]);
            }

            $this->putBack($actor, $sale, $reason);

            $parts = $this->netRefunds($sale);
            $this->writePayments($actor, $sale, $parts, PaymentKind::Remboursement, $place);

            $sale->status = SaleStatus::Annulee;
            $sale->cancelled_by = $actor->id;
            $sale->cancelled_at = now();
            $sale->cancellation_reason = $reason;
            $sale->save();

            $this->logSale($actor, $sale, 'Vente annulée', [
                'reason' => $reason,
                'refunded' => array_sum(array_column($parts, 'amount')),
            ] + ($givenBack ? ['traded_imei' => $givenBack->imei] : []));

            return $sale;
        });
    }

    /** Un SAV en cours ou un échange (un remplaçant que la vente ne saurait reprendre) interdisent l'annulation. */
    private function ensureNoAfterSaleBlocks(Sale $sale): void
    {
        $afterSales = AfterSale::withoutGlobalScope('shop')->where('sale_id', $sale->id)->get();

        if ($afterSales->contains(fn (AfterSale $a) => $a->status->isActive())) {
            throw new StockRuleViolation(['sale' => 'Cette vente a un SAV en cours : traitez-le d\'abord.']);
        }
        if ($afterSales->contains(fn (AfterSale $a) => $a->status === AfterSaleStatus::Termine && $a->decision === AfterSaleDecision::Echange)) {
            throw new StockRuleViolation(['sale' => 'Un appareil de cette vente a été échangé : elle ne peut plus être annulée.']);
        }
    }

    /**
     * Remboursements du net : par poche (dans l'ordre de CashBucket), encaissé − remboursé sur les paiements de la
     * vente, si > 0, sans jamais dépasser le net global restant. Référence : celle du premier encaissement de la poche.
     *
     * @return list<array{method: PaymentMethod, network: ?MobileNetwork, reference: ?string, amount: int}>
     */
    private function netRefunds(Sale $sale): array
    {
        $byBucket = Payment::withoutGlobalScopes()->where('sale_id', $sale->id)->orderBy('id')->get()
            ->groupBy(fn (Payment $p) => CashBucket::of($p->method, $p->network)->value);

        $remaining = $sale->netPaid();
        $parts = [];
        foreach (CashBucket::cases() as $bucket) {
            $payments = $byBucket->get($bucket->value, collect());
            $collected = $payments->where('kind', PaymentKind::Encaissement);
            $net = (int) $collected->sum('amount') - (int) $payments->where('kind', PaymentKind::Remboursement)->sum('amount');
            $amount = min($net, $remaining);
            if ($amount <= 0) {
                continue;
            }

            $parts[] = [
                'method' => $bucket->method(),
                'network' => $bucket->network(),
                'reference' => $collected->first()?->reference,
                'amount' => $amount,
            ];
            $remaining -= $amount;
        }

        return $parts;
    }
}
