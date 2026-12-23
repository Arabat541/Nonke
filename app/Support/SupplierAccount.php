<?php

namespace App\Support;

use App\Enums\SupplierEntryType;
use App\Exceptions\StockRuleViolation;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Compte d'un fournisseur dans une boutique : soldes, et seule porte d'écriture du grand livre.
 *
 * Écritures : dans une transaction qui a d'abord verrouillé la boutique du compte (Shop::whereKey($id)->lockForUpdate()).
 * Lectures : sans portée de boutique ; l'appelant vérifie que le lecteur a droit à ce compte.
 */
class SupplierAccount
{
    /** Reste dû d'une facture. */
    public static function due(int $purchaseId): int
    {
        return (int) SupplierLedgerEntry::withoutGlobalScopes()->where('purchase_id', $purchaseId)->sum('amount');
    }

    /** Avoir disponible (positif) : lignes rattachées à aucune facture. */
    public static function credit(int $shopId, int $supplierId): int
    {
        return -(int) self::account($shopId, $supplierId)->whereNull('purchase_id')->sum('amount');
    }

    /**
     * Avoirs disponibles, par boutique puis fournisseur, d'une boutique ou de toutes.
     *
     * @return array<int, array<int, int>>
     */
    public static function credits(?int $shopId = null): array
    {
        return SupplierLedgerEntry::withoutGlobalScopes()->whereNull('purchase_id')
            ->when($shopId !== null, fn ($query) => $query->where('shop_id', $shopId))
            ->groupBy('shop_id', 'supplier_id')->selectRaw('shop_id, supplier_id, -SUM(amount) AS credit')
            ->havingRaw('SUM(amount) < 0')->get()
            ->groupBy('shop_id')->map(fn ($rows) => $rows->mapWithKeys(fn ($row) => [$row->supplier_id => (int) $row->credit])->all())
            ->all();
    }

    /** Solde d'un compte, ou de toutes les boutiques : + à payer, − avoir. */
    public static function balance(int $supplierId, ?int $shopId = null): int
    {
        return (int) SupplierLedgerEntry::withoutGlobalScopes()->where('supplier_id', $supplierId)
            ->when($shopId !== null, fn ($query) => $query->where('shop_id', $shopId))
            ->sum('amount');
    }

    /**
     * Totaux des comptes d'une boutique ou de toutes, groupés par `shop_id` ou `supplier_id` : `due` (reste dû), `late`
     * (part en retard), `soon` (part à payer d'aujourd'hui à J+7) et `credit` (avoir disponible). Dette et avoir
     * restent séparés : ceux de deux boutiques ne se compensent pas.
     *
     * @return Builder<SupplierLedgerEntry>
     */
    public static function totalsBy(string $column, ?int $shopId): Builder
    {
        return SupplierLedgerEntry::withoutGlobalScopes()->from('supplier_ledger_entries as e')
            ->leftJoin('purchases as p', 'p.id', '=', 'e.purchase_id')
            ->when($shopId !== null, fn ($query) => $query->where('e.shop_id', $shopId))
            ->groupBy("e.{$column}")->select("e.{$column}")
            ->selectRaw('SUM(CASE WHEN e.purchase_id IS NOT NULL THEN e.amount ELSE 0 END) AS due')
            ->selectRaw('SUM(CASE WHEN p.due_on < ? THEN e.amount ELSE 0 END) AS late', [today()->toDateString()])
            ->selectRaw('SUM(CASE WHEN p.due_on BETWEEN ? AND ? THEN e.amount ELSE 0 END) AS soon', [today()->toDateString(), today()->addDays(7)->toDateString()])
            ->selectRaw('-SUM(CASE WHEN e.purchase_id IS NULL THEN e.amount ELSE 0 END) AS credit');
    }

    /**
     * Vrai si aucun compte, dans aucune boutique, n'a de reste dû ni d'avoir. Compte par compte : la dette d'une boutique
     * et l'avoir d'une autre ne s'annulent pas (dans un même compte, les deux n'existent jamais ensemble).
     */
    public static function isSettled(int $supplierId): bool
    {
        return SupplierLedgerEntry::withoutGlobalScopes()->where('supplier_id', $supplierId)
            ->groupBy('shop_id')->havingRaw('SUM(amount) <> 0')->select('shop_id')->get()->isEmpty();
    }

    /**
     * Factures avec un reste dû, dans l'ordre où elles se règlent (date limite, puis id). Attribut `due` : le reste.
     *
     * @return Collection<int, Purchase>
     */
    public static function openPurchases(int $shopId, int $supplierId): Collection
    {
        $dues = self::purchaseSums($shopId, $supplierId)->filter(fn (int $sum) => $sum > 0);

        return Purchase::withoutGlobalScopes()->whereKey($dues->keys())->orderBy('due_on')->orderBy('id')->get()
            // Attribut calculé, jamais enregistré : marqué d'origine pour ne pas partir dans un save().
            ->each(fn (Purchase $purchase) => $purchase->setAttribute('due', $dues[$purchase->id])->syncOriginalAttribute('due'));
    }

    /**
     * Ligne sur une facture (montant signé), puis imputation des avoirs. Une correction ou des frais qui rouvrent
     * une facture soldée lui donnent une nouvelle date limite, pour ne pas naître « en retard ».
     * Le jeton est seulement enregistré : l'action cherche elle-même un rejeu (LocksShop::onceInShopTransaction).
     */
    public static function charge(
        Purchase $purchase,
        SupplierEntryType $type,
        int $amount,
        Model $document,
        ?User $actor,
        ?string $reason = null,
        ?string $key = null,
    ): SupplierLedgerEntry {
        $reopens = $amount > 0
            && in_array($type, [SupplierEntryType::Correction, SupplierEntryType::FraisReparation], true)
            && self::due($purchase->id) === 0;

        $entry = self::write($purchase->shop_id, $purchase->supplier_id, $purchase->id, $type, $amount, $document, $actor, $reason, $key);

        if ($reopens) {
            $terms = (int) Supplier::whereKey($purchase->supplier_id)->value('payment_terms_days');
            $purchase->update(['due_on' => today()->addDays($terms)]);
        }

        self::rebalance($purchase->shop_id, $purchase->supplier_id, $actor);

        return $entry;
    }

    /** Ligne sans facture (montant signé : un avoir est négatif, son remboursement positif), puis imputation. */
    public static function creditEntry(
        int $shopId,
        int $supplierId,
        SupplierEntryType $type,
        int $amount,
        Model $document,
        ?User $actor,
    ): SupplierLedgerEntry {
        $entry = self::write($shopId, $supplierId, null, $type, $amount, $document, $actor);

        self::rebalance($shopId, $supplierId, $actor);

        return $entry;
    }

    /**
     * Annule les lignes d'un paiement ou d'un avoir remboursé : l'inverse de chacune, sur la même facture, puis une seule
     * imputation. La date limite des factures rouvertes ne change pas.
     */
    public static function reverse(SupplierPayment $payment, SupplierPayment $cancellation, ?User $actor): void
    {
        foreach ($payment->ledgerEntries()->withoutGlobalScopes()->orderBy('id')->get() as $entry) {
            self::write($entry->shop_id, $entry->supplier_id, $entry->purchase_id, SupplierEntryType::Annulation, -$entry->amount, $cancellation, $actor);
        }

        self::rebalance($payment->shop_id, $payment->supplier_id, $actor);
    }

    /** Règle d'imputation unique : après elle, un compte n'a jamais un reste dû et un avoir disponible ensemble. */
    public static function rebalance(int $shopId, int $supplierId, ?User $actor): void
    {
        // 1. Factures passées sous 0 : l'excédent devient un avoir disponible.
        foreach (self::purchaseSums($shopId, $supplierId)->filter(fn (int $sum) => $sum < 0) as $purchaseId => $sum) {
            self::pair(Purchase::withoutGlobalScopes()->findOrFail($purchaseId), -$sum, $actor);
        }

        // 2. L'avoir disponible règle les restes dus, date limite la plus ancienne d'abord.
        $credit = self::credit($shopId, $supplierId);
        if ($credit <= 0) {
            return;
        }

        foreach (self::openPurchases($shopId, $supplierId) as $purchase) {
            $used = min($credit, $purchase->due);
            self::pair($purchase, -$used, $actor);
            $credit -= $used;
            if ($credit === 0) {
                break;
            }
        }
    }

    /** Deux lignes de somme nulle : $amount sur la facture, l'inverse sur l'avoir disponible. */
    private static function pair(Purchase $purchase, int $amount, ?User $actor): void
    {
        self::write($purchase->shop_id, $purchase->supplier_id, $purchase->id, SupplierEntryType::ImputationAvoir, $amount, $purchase, $actor);
        self::write($purchase->shop_id, $purchase->supplier_id, null, SupplierEntryType::ImputationAvoir, -$amount, $purchase, $actor);
    }

    private static function write(
        int $shopId,
        int $supplierId,
        ?int $purchaseId,
        SupplierEntryType $type,
        int $amount,
        Model $document,
        ?User $actor,
        ?string $reason = null,
        ?string $key = null,
    ): SupplierLedgerEntry {
        if ($amount === 0) {
            throw new StockRuleViolation(['amount' => 'Le montant doit être différent de 0.']);
        }

        $entry = SupplierLedgerEntry::create([
            'shop_id' => $shopId,
            'supplier_id' => $supplierId,
            'purchase_id' => $purchaseId,
            'type' => $type,
            'amount' => $amount,
            'reason' => $reason,
            'document_type' => $document->getMorphClass(),
            'document_id' => $document->getKey(),
            'user_id' => $actor?->id,
            'idempotency_key' => $key,
        ]);

        // BelongsToShop remet la boutique d'un non-patron : sans ce refus, la ligne irait en silence dans le mauvais compte.
        if ($entry->shop_id !== $shopId) {
            throw new LogicException("Seul le patron écrit dans le compte fournisseur d'une autre boutique.");
        }

        return $entry;
    }

    /** @return \Illuminate\Support\Collection<int, int> facture => somme de ses lignes */
    private static function purchaseSums(int $shopId, int $supplierId): \Illuminate\Support\Collection
    {
        return self::account($shopId, $supplierId)->whereNotNull('purchase_id')
            ->groupBy('purchase_id')->selectRaw('purchase_id, SUM(amount) AS total')
            ->pluck('total', 'purchase_id')->map(fn ($sum) => (int) $sum);
    }

    /** @return Builder<SupplierLedgerEntry> */
    private static function account(int $shopId, int $supplierId): Builder
    {
        return SupplierLedgerEntry::withoutGlobalScopes()->where('shop_id', $shopId)->where('supplier_id', $supplierId);
    }
}
