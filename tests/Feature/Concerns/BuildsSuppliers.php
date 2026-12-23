<?php

namespace Tests\Feature\Concerns;

use App\Actions\Stock\RecordPurchase;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\SupplierPaymentKind;
use App\Enums\SupplierPaymentSource;
use App\Models\CashMovement;
use App\Models\PhoneModel;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Support\Str;

/** Fournisseurs, factures d'un appareil et paiements hors caisse, avec les invariants du compte fournisseur. */
trait BuildsSuppliers
{
    use BuildsCash;

    private int $imeiSerial = 350000000000000;

    protected function supplier(array $attributes = []): Supplier
    {
        return Supplier::factory()->create($attributes);
    }

    /** Facture d'un appareil d'occasion à $cost, boutique A, enregistrée par le patron sauf indication contraire. */
    protected function purchaseOf(Supplier $s, int $cost, array $overrides = [], ?User $actor = null): Purchase
    {
        $actor ??= $this->patron;
        $this->actAs($actor);

        return app(RecordPurchase::class)->handle($actor, $overrides + [
            'shop_id' => $this->a->id,
            'supplier_id' => $s->id,
            'invoice_number' => null,
            'purchased_on' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
            'devices' => [[
                'phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => (string) ++$this->imeiSerial,
                'condition' => 'occasion', 'acquisition_cost' => $cost,
            ]],
            'accessories' => [],
        ]);
    }

    /** Paiement hors caisse en espèces, par le patron, sur cette facture. */
    protected function payOutside(Purchase $p, int $amount): SupplierPayment
    {
        $this->actAs($this->patron);

        return app(RecordSupplierPayment::class)->handle(
            $this->patron, $p->supplierRecord, $p->shop_id, SupplierPaymentSource::HorsCaisse, null,
            CashBucket::Especes, $amount, null, null, null, $p, (string) Str::uuid(),
        );
    }

    /**
     * Les invariants de tous les comptes : reste dû ≥ 0 ; jamais un reste dû et un avoir disponible ensemble ;
     * paiement caisse = une ligne de caisse de même montant signé, banque ou hors caisse = aucune.
     */
    protected function assertAccountsHold(): void
    {
        $entries = SupplierLedgerEntry::withoutGlobalScopes()->get();

        foreach ($entries->groupBy(fn ($e) => "{$e->shop_id}-{$e->supplier_id}") as $account => $lines) {
            $dues = $lines->whereNotNull('purchase_id')->groupBy('purchase_id')->map->sum('amount');
            $credit = -$lines->whereNull('purchase_id')->sum('amount');

            foreach ($dues as $purchaseId => $due) {
                $this->assertGreaterThanOrEqual(0, $due, "Facture {$purchaseId} : reste dû négatif");
            }
            $this->assertGreaterThanOrEqual(0, $credit, "Compte {$account} : avoir négatif");
            $this->assertFalse($dues->sum() > 0 && $credit > 0, "Compte {$account} : un reste dû et un avoir disponible ensemble");
        }

        foreach (SupplierPayment::withoutGlobalScopes()->get() as $payment) {
            $out = fn (SupplierPayment $p) => $p->kind === SupplierPaymentKind::Paiement ? -$p->amount : $p->amount;
            $signed = $payment->kind === SupplierPaymentKind::Annulation
                ? -$out(SupplierPayment::withoutGlobalScopes()->findOrFail($payment->cancels_id))
                : $out($payment);

            $this->assertSame($signed, $entries->where('document_type', 'supplier_payment')->where('document_id', $payment->id)->sum('amount'), "Paiement {$payment->id} : grand livre");

            $lines = CashMovement::withoutGlobalScopes()->where('source_type', 'supplier_payment')->where('source_id', $payment->id)->get();
            if ($payment->source !== SupplierPaymentSource::Caisse) {
                $this->assertCount(0, $lines, "Paiement {$payment->id} hors caisse : aucune ligne de caisse attendue");

                continue;
            }
            $this->assertCount(1, $lines, "Paiement {$payment->id} : une ligne de caisse attendue");
            $this->assertSame($signed, $lines[0]->amount);
            $this->assertSame($payment->shop_id, $lines[0]->shop_id);
            $this->assertSame($payment->bucket, $lines[0]->bucket);
            $this->assertSame($payment->reference, $lines[0]->reference);
        }
    }
}
