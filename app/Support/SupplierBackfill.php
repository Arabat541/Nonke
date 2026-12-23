<?php

namespace App\Support;

use App\Enums\CashMovementType;
use App\Enums\DeviceOrigin;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentKind;
use App\Enums\SupplierPaymentSource;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reprise des arrivages et paiements de l'étape 5 dans les comptes fournisseurs (migration 2026_12_23_060003).
 *
 * Ni le reste dû d'un arrivage ni un solde de caisse ne changent : le reste devient la dette, aucun paiement n'est
 * inventé. S'exécute hors requête (aucun utilisateur connecté) : les boutiques et auteurs d'origine sont gardés.
 *
 * Seule écriture directe tolérée sur la caisse, registre en ajout seul : la source d'une ligne de paiement fournisseur
 * passe de l'arrivage au paiement (et inversement au retour arrière). Rien d'autre de la ligne ne change.
 */
class SupplierBackfill
{
    /** Rejouable : un arrivage qui a déjà sa fiche fournisseur est ignoré. */
    public static function run(): void
    {
        DB::transaction(function () {
            $accounts = [];

            foreach (DB::table('purchases')->whereNull('supplier_id')->lazyById(500) as $purchase) {
                $supplier = self::supplierNamed($purchase->supplier);

                DB::table('purchases')->where('id', $purchase->id)->update([
                    'supplier_id' => $supplier->id,
                    'supplier' => $supplier->name,
                    'due_on' => $purchase->purchased_on,
                    'warranty_days' => 0,
                ]);

                if ($purchase->total > 0) {
                    self::entry($purchase, $supplier->id, SupplierEntryType::Achat, (int) $purchase->total, 'purchase', $purchase->id, $purchase->user_id, $purchase->created_at);
                }

                self::takeOverPayments($purchase, $supplier->id);

                $accounts["{$purchase->shop_id}-{$supplier->id}"] = [$purchase->shop_id, $supplier->id];
            }

            self::linkDevices();

            foreach ($accounts as [$shopId, $supplierId]) {
                SupplierAccount::rebalance($shopId, $supplierId, null);
            }
        });
    }

    /**
     * Rend aux lignes de caisse leur arrivage pour source, avant que les tables des comptes soient retirées.
     * Un paiement réparti sur plusieurs factures revient sur la première ; un paiement hors caisse est perdu.
     */
    public static function revert(): void
    {
        DB::transaction(function () {
            $lines = DB::table('cash_movements')
                ->where('type', CashMovementType::Fournisseur->value)->where('source_type', 'supplier_payment')
                ->lazyById(500);

            foreach ($lines as $line) {
                $purchaseId = DB::table('supplier_ledger_entries')
                    ->where('document_type', 'supplier_payment')->where('document_id', $line->source_id)
                    ->where('type', SupplierEntryType::Paiement->value)
                    ->orderBy('id')->value('purchase_id');

                DB::table('cash_movements')->where('id', $line->id)->update(['source_type' => 'purchase', 'source_id' => $purchaseId]);
            }
        });
    }

    /**
     * La comparaison est faite par MySQL, comme l'index unique : casse et accents ignorés. La première orthographe
     * rencontrée reste ; une fiche existante, même archivée, est reprise.
     */
    private static function supplierNamed(string $name): Supplier
    {
        $name = Str::squish($name);

        return Supplier::where('name', $name)->first() ?? Supplier::create(['name' => $name]);
    }

    private static function takeOverPayments(object $purchase, int $supplierId): void
    {
        $lines = DB::table('cash_movements')
            ->where('type', CashMovementType::Fournisseur->value)
            ->where('source_type', 'purchase')->where('source_id', $purchase->id)
            ->orderBy('id')->get();

        foreach ($lines as $line) {
            $payment = SupplierPayment::create([
                'shop_id' => $line->shop_id,
                'supplier_id' => $supplierId,
                'kind' => SupplierPaymentKind::Paiement,
                'source' => SupplierPaymentSource::Caisse,
                'method' => $line->method,
                'network' => $line->network,
                'reference' => $line->reference,
                'amount' => -$line->amount,
                'paid_on' => substr($line->created_at, 0, 10),
                'user_id' => $line->user_id,
                'created_at' => $line->created_at,
            ]);

            self::entry($purchase, $supplierId, SupplierEntryType::Paiement, (int) $line->amount, 'supplier_payment', $payment->id, $line->user_id, $line->created_at);

            DB::table('cash_movements')->where('id', $line->id)->update(['source_type' => $payment->getMorphClass(), 'source_id' => $payment->id]);
        }
    }

    /** Ligne de compte datée d'origine : SupplierAccount, lui, date toujours du jour. */
    private static function entry(object $purchase, int $supplierId, SupplierEntryType $type, int $amount, string $documentType, int $documentId, ?int $userId, ?string $at): void
    {
        SupplierLedgerEntry::create([
            'shop_id' => $purchase->shop_id,
            'supplier_id' => $supplierId,
            'purchase_id' => $purchase->id,
            'type' => $type,
            'amount' => $amount,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'user_id' => $userId,
            'created_at' => $at,
        ]);
    }

    /** Arrivage du dernier achat de chaque appareil ; un appareil venu d'un troc n'en a pas. */
    private static function linkDevices(): void
    {
        DB::table('devices')->whereNull('purchase_id')->where('origin', DeviceOrigin::Achat->value)->update([
            'purchase_id' => DB::raw("(SELECT document_id FROM stock_movements
                WHERE item_type = 'device' AND item_id = devices.id AND type = 'achat' AND document_type = 'purchase'
                ORDER BY id DESC LIMIT 1)"),
        ]);
    }
}
