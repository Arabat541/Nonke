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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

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
    /**
     * Rejouable : un arrivage qui a déjà sa fiche fournisseur n'est pas repris une seconde fois ; ses lignes de caisse
     * revenues sur lui par revert() retrouvent leur paiement.
     */
    public static function run(): void
    {
        DB::transaction(function () {
            self::relinkPayments();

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
     *
     * Après un usage réel de l'étape 6, restaurer une sauvegarde au lieu de revenir en arrière : les lignes de caisse
     * d'annulation de paiement et d'avoir remboursé ne sont pas traitées.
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
     * Après un retour arrière de cette seule reprise, les paiements existent toujours mais leur ligne de caisse pointe
     * de nouveau sur l'arrivage : on les rattache au lieu d'en créer d'autres. Des paiements identiques s'apparient dans
     * l'ordre des id, et un paiement qui a retrouvé sa ligne n'est plus proposé.
     */
    private static function relinkPayments(): void
    {
        $lines = DB::table('cash_movements')
            ->join('purchases', 'purchases.id', '=', 'cash_movements.source_id')
            ->where('cash_movements.type', CashMovementType::Fournisseur->value)
            ->where('cash_movements.source_type', 'purchase')
            ->whereNotNull('purchases.supplier_id')
            ->orderBy('cash_movements.id')
            ->get('cash_movements.*');

        foreach ($lines as $line) {
            // Le montant est celui du paiement, pas de la ligne de compte : un paiement réparti n'en a qu'une part ici.
            // En service, la ligne de caisse est datée juste après le paiement, parfois la seconde suivante.
            $paymentId = DB::table('supplier_payments AS p')
                ->where('p.kind', SupplierPaymentKind::Paiement->value)
                ->where('p.source', SupplierPaymentSource::Caisse->value)
                ->where('p.shop_id', $line->shop_id)
                ->where('p.method', $line->method)
                ->where('p.network', $line->network)
                ->where('p.reference', $line->reference)
                ->where('p.amount', -$line->amount)
                ->whereBetween('p.created_at', [Carbon::parse($line->created_at)->subSeconds(5)->toDateTimeString(), $line->created_at])
                ->whereExists(fn ($query) => $query->from('supplier_ledger_entries AS e')
                    ->where('e.document_type', 'supplier_payment')->whereColumn('e.document_id', 'p.id')
                    ->where('e.purchase_id', $line->source_id))
                ->whereNotExists(fn ($query) => $query->from('cash_movements AS c')
                    ->where('c.source_type', 'supplier_payment')->whereColumn('c.source_id', 'p.id'))
                ->orderByDesc('p.created_at')->orderBy('p.id')
                ->value('p.id');

            if ($paymentId === null) {
                throw new LogicException("Reprise impossible : aucun paiement fournisseur ne correspond à la ligne de caisse n° {$line->id}.");
            }

            DB::table('cash_movements')->where('id', $line->id)->update(['source_type' => 'supplier_payment', 'source_id' => $paymentId]);
        }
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
