<?php

namespace Tests\Feature;

use App\Actions\Suppliers\RecordSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierPaymentSource;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Support\Cash;
use App\Support\SupplierAccount;
use App\Support\SupplierBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

/** Reprise des données de l'étape 5 : arrivages sans fiche, paiements sortis de la caisse avec l'arrivage pour source. */
class SupplierBackfillTest extends TestCase
{
    use BuildsSuppliers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
    }

    /** Arrivage tel que l'étape 5 l'enregistrait : un nom en texte, ni fiche, ni date limite, ni compte. */
    private function oldPurchase(string $supplier, int $total, string $at = '2026-12-10 09:00:00', ?int $shopId = null): int
    {
        return DB::table('purchases')->insertGetId([
            'shop_id' => $shopId ?? $this->a->id, 'user_id' => $this->patron->id, 'supplier' => $supplier,
            'purchased_on' => substr($at, 0, 10), 'total' => $total, 'idempotency_key' => (string) Str::uuid(),
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    /** Ligne de caisse d'un paiement de l'étape 5. */
    private function oldPayment(int $purchaseId, int $amount, array $with = []): int
    {
        return DB::table('cash_movements')->insertGetId($with + [
            'shop_id' => $this->a->id, 'place' => 'coffre', 'method' => 'especes', 'network' => null, 'reference' => null,
            'amount' => -$amount, 'type' => 'fournisseur', 'reason' => "Arrivage n° {$purchaseId}",
            'source_type' => 'purchase', 'source_id' => $purchaseId, 'user_id' => $this->gerantA->id,
            'idempotency_key' => (string) Str::uuid(), 'created_at' => '2026-12-15 17:30:00',
        ]);
    }

    private function oldDevice(array $attributes = []): int
    {
        return Device::factory()->create($attributes + ['shop_id' => $this->a->id])->id;
    }

    private function bought(int $deviceId, int $purchaseId): void
    {
        DB::table('stock_movements')->insert([
            'shop_id' => $this->a->id, 'item_type' => 'device', 'item_id' => $deviceId, 'type' => 'achat', 'quantity' => 1,
            'unit_cost' => 1000, 'document_type' => 'purchase', 'document_id' => $purchaseId, 'created_at' => now(),
        ]);
    }

    /** @return array<int, object> */
    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    public function test_un_fournisseur_par_nom(): void
    {
        $first = $this->oldPurchase('Grossiste Adjamé', 1000);
        $second = $this->oldPurchase('grossiste  adjame', 2000);
        $third = $this->oldPurchase('Ets Koné', 3000);

        SupplierBackfill::run();

        $this->assertSame(['Grossiste Adjamé', 'Ets Koné'], Supplier::orderBy('id')->pluck('name')->all());
        $grossiste = Supplier::where('name', 'Grossiste Adjamé')->value('id');
        foreach ([$first, $second] as $id) {
            $purchase = Purchase::findOrFail($id);
            $this->assertSame([$grossiste, 'Grossiste Adjamé'], [$purchase->supplier_id, $purchase->supplier]);
        }
        $this->assertSame('Ets Koné', Purchase::findOrFail($third)->supplier);
    }

    public function test_une_fiche_existante_meme_archivee_est_reprise(): void
    {
        $known = $this->supplier(['name' => 'Ets Koné', 'archived_at' => now()]);
        $id = $this->oldPurchase('ETS  KONE', 1000);

        SupplierBackfill::run();

        $this->assertSame(1, Supplier::count());
        $this->assertSame($known->id, Purchase::findOrFail($id)->supplier_id);
    }

    public function test_restes_et_soldes_identiques(): void
    {
        $paid = $this->oldPurchase('Grossiste Adjamé', 100000);
        $partial = $this->oldPurchase('Grossiste Adjamé', 415000);
        $unpaid = $this->oldPurchase('Ets Koné', 80000);
        $empty = $this->oldPurchase('Ets Koné', 0);
        $this->oldPayment($paid, 100000, ['place' => 'tiroir']);
        $this->oldPayment($partial, 150000);

        $balances = fn () => [Cash::balances($this->a->id, CashPlace::Tiroir), Cash::balances($this->a->id, CashPlace::Coffre)];
        $cash = fn () => array_map(fn (array $row) => array_diff_key($row, ['source_type' => 1, 'source_id' => 1]), $this->rows('cash_movements'));
        [$before, $lines] = [$balances(), $cash()];

        SupplierBackfill::run();

        $this->assertSame([0, 265000, 80000, 0], array_map(fn (int $id) => Purchase::findOrFail($id)->remaining(), [$paid, $partial, $unpaid, $empty]));
        $this->assertSame($before, $balances());
        $this->assertSame($lines, $cash());
        $this->assertSame(['supplier_payment'], CashMovement::distinct()->pluck('source_type')->all());
        $this->assertSame(0, SupplierLedgerEntry::where('purchase_id', $empty)->count());

        $purchase = Purchase::findOrFail($unpaid);
        $this->assertSame('2026-12-10', $purchase->due_on->toDateString());
        $this->assertSame(0, $purchase->warranty_days);
        $line = SupplierLedgerEntry::where('purchase_id', $unpaid)->sole();
        $this->assertSame(['achat', 80000, 'purchase', $unpaid, $this->patron->id, '2026-12-10 09:00:00'], [
            $line->type->value, $line->amount, $line->document_type, $line->document_id, $line->user_id, $line->created_at->toDateTimeString(),
        ]);
        $this->assertAccountsHold();
    }

    public function test_paiement_repris(): void
    {
        $id = $this->oldPurchase('Ets Koné', 90000);
        $lineId = $this->oldPayment($id, 40000, ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'TX-9']);

        SupplierBackfill::run();

        $payment = SupplierPayment::sole();
        $this->assertSame(
            [$this->a->id, 'paiement', 'caisse', 'mobile_money', 'wave', 'TX-9', 40000, '2026-12-15', $this->gerantA->id, '2026-12-15 17:30:00'],
            [$payment->shop_id, $payment->kind->value, $payment->source->value, $payment->method->value, $payment->network->value, $payment->reference, $payment->amount, $payment->paid_on->toDateString(), $payment->user_id, $payment->created_at->toDateTimeString()],
        );
        $this->assertSame($payment->id, CashMovement::findOrFail($lineId)->source_id);
        $line = $payment->ledgerEntries()->sole();
        $this->assertSame([$id, -40000, '2026-12-15 17:30:00'], [$line->purchase_id, $line->amount, $line->created_at->toDateTimeString()]);
    }

    public function test_appareils_rattaches_au_dernier_achat(): void
    {
        $first = $this->oldPurchase('Ets Koné', 1000);
        $second = $this->oldPurchase('Ets Koné', 1000);
        $twice = $this->oldDevice();
        $tradeIn = $this->oldDevice(['origin' => 'troc']);
        $this->bought($twice, $first);
        $this->bought($twice, $second);
        $this->bought($tradeIn, $first);

        SupplierBackfill::run();

        $this->assertSame($second, Device::findOrFail($twice)->purchase_id);
        $this->assertNull(Device::findOrFail($tradeIn)->purchase_id);
    }

    public function test_rejouer_n_ecrit_rien(): void
    {
        $id = $this->oldPurchase('Ets Koné', 90000);
        $this->oldPayment($id, 40000);
        $this->bought($this->oldDevice(), $id);
        $snapshot = fn () => array_map($this->rows(...), ['suppliers', 'purchases', 'devices', 'supplier_payments', 'supplier_ledger_entries', 'cash_movements']);

        SupplierBackfill::run();
        $before = $snapshot();
        $this->travel(1)->days();
        SupplierBackfill::run();

        $this->assertSame($before, $snapshot());
    }

    public function test_deux_boutiques_deux_comptes(): void
    {
        $inA = $this->oldPurchase('Ets Koné', 90000);
        $inB = $this->oldPurchase('ets kone', 50000, shopId: $this->b->id);
        $this->oldPayment($inA, 90000);
        $this->oldPayment($inB, 20000, ['shop_id' => $this->b->id]);

        SupplierBackfill::run();

        $supplier = Supplier::sole();
        $this->assertSame($this->b->id, SupplierPayment::where('amount', 20000)->sole()->shop_id);
        foreach ([$inA => $this->a->id, $inB => $this->b->id] as $purchaseId => $shopId) {
            $this->assertSame([$shopId, $shopId], SupplierLedgerEntry::where('purchase_id', $purchaseId)->pluck('shop_id')->all());
        }
        $this->assertSame([0, 30000], [SupplierAccount::balance($supplier->id, $this->a->id), SupplierAccount::balance($supplier->id, $this->b->id)]);
        $this->assertAccountsHold();
    }

    /** Retour arrière de la seule reprise puis nouvelle migration : la caisse retrouve ses paiements, sans en recréer. */
    private function assertReplayRestores(): void
    {
        $snapshot = fn () => array_map($this->rows(...), ['cash_movements', 'supplier_payments', 'supplier_ledger_entries']);
        $before = $snapshot();

        SupplierBackfill::revert();
        SupplierBackfill::run();

        $this->assertSame($before, $snapshot());
        $this->assertAccountsHold();
    }

    public function test_rejouer_apres_revert_rattache_les_paiements(): void
    {
        $first = $this->oldPurchase('Ets Koné', 90000);
        $second = $this->oldPurchase('Ets Koné', 50000);
        $this->oldPayment($first, 40000);
        $this->oldPayment($second, 50000);
        SupplierBackfill::run();

        $this->assertReplayRestores();
    }

    public function test_rejouer_apres_revert_avec_deux_paiements_identiques(): void
    {
        $id = $this->oldPurchase('Ets Koné', 90000);
        $this->oldPayment($id, 30000);
        $this->oldPayment($id, 30000);
        SupplierBackfill::run();

        $this->assertReplayRestores();
    }

    public function test_rejouer_apres_revert_avec_un_paiement_sur_deux_factures(): void
    {
        $this->oldPurchase('Ets Koné', 30000);
        $this->oldPurchase('Ets Koné', 50000);
        SupplierBackfill::run();
        DB::table('cash_movements')->insert([
            'shop_id' => $this->a->id, 'place' => 'tiroir', 'method' => 'especes', 'amount' => 100000, 'type' => 'ajustement', 'created_at' => now(),
        ]);
        $this->actAs($this->patron);
        app(RecordSupplierPayment::class)->handle(
            $this->patron, Supplier::sole(), $this->a->id, SupplierPaymentSource::Caisse, CashPlace::Tiroir,
            CashBucket::Especes, 60000, null, null, null, null, (string) Str::uuid(),
        );
        // En service, la ligne de caisse peut être datée de la seconde qui suit celle du paiement.
        DB::table('cash_movements')->where('source_type', 'supplier_payment')->update(['created_at' => now()->addSecond()]);
        $this->assertSame(2, SupplierPayment::sole()->ledgerEntries()->count());

        $this->assertReplayRestores();
    }

    public function test_une_ligne_sans_paiement_correspondant_est_refusee(): void
    {
        $id = $this->oldPurchase('Ets Koné', 90000);
        SupplierBackfill::run();
        $this->oldPayment($id, 10000);

        $this->expectException(LogicException::class);
        SupplierBackfill::run();
    }

    public function test_revert_remet_la_source(): void
    {
        $first = $this->oldPurchase('Ets Koné', 90000);
        $second = $this->oldPurchase('Ets Koné', 50000);
        $this->oldPayment($second, 50000);
        $this->oldPayment($first, 40000);
        $before = $this->rows('cash_movements');

        SupplierBackfill::run();
        SupplierBackfill::revert();

        $this->assertSame($before, $this->rows('cash_movements'));
    }
}
