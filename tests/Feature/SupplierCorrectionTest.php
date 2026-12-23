<?php

namespace Tests\Feature;

use App\Actions\Cash\CloseCash;
use App\Actions\Cash\CountCash;
use App\Actions\Cash\ReviewCashCount;
use App\Actions\Stock\CorrectDevice;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\SendTransfer;
use App\Actions\Suppliers\CancelSupplierPayment;
use App\Actions\Suppliers\CorrectSupplierAccount;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Actions\Suppliers\RefundSupplierCredit;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\DeviceOrigin;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentKind;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\ActivityPresenter;
use App\Support\ShopContext;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

class SupplierCorrectionTest extends TestCase
{
    use BuildsSuppliers, RefreshDatabase;

    private Supplier $grossiste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
        $this->gerantA->givePermissionTo('fournisseurs.payer');
        $this->grossiste = $this->supplier(['name' => 'Grossiste Adjamé', 'payment_terms_days' => 30]);
    }

    /** Paiement depuis la caisse de A, par le gérant. */
    private function payFromCash(int $amount, CashPlace $place, ?Purchase $purchase = null, CashBucket $bucket = CashBucket::Especes, ?string $reference = null): SupplierPayment
    {
        $this->actAs($this->gerantA);

        return app(RecordSupplierPayment::class)->handle(
            $this->gerantA, $this->grossiste, $this->a->id, SupplierPaymentSource::Caisse, $place,
            $bucket, $amount, $reference, null, null, $purchase, (string) Str::uuid(),
        );
    }

    private function cancel(SupplierPayment $payment, ?CashPlace $place = null, ?string $reason = 'Saisi deux fois', ?User $actor = null): SupplierPayment
    {
        $actor ??= $this->patron;
        $this->actAs($actor);

        return app(CancelSupplierPayment::class)->handle($actor, $payment, $reason, $place);
    }

    /** Avoir remboursé dans le tiroir de A, en espèces, par le gérant ; $with remplace un paramètre. */
    private function refund(mixed $amount, array $with = []): SupplierPayment
    {
        $actor = $with['actor'] ?? $this->gerantA;
        $this->actAs($actor);

        return app(RefundSupplierCredit::class)->handle(
            $actor, $this->grossiste, $this->a->id, $with['source'] ?? SupplierPaymentSource::Caisse,
            array_key_exists('place', $with) ? $with['place'] : CashPlace::Tiroir, $with['bucket'] ?? CashBucket::Especes,
            $amount, $with['reference'] ?? null, $with['paidOn'] ?? null, $with['note'] ?? null, $with['key'] ?? (string) Str::uuid(),
        );
    }

    private function correct(Purchase $purchase, mixed $amount, ?string $reason = 'Quantité mal saisie', ?string $key = null, ?User $actor = null): SupplierLedgerEntry
    {
        $actor ??= $this->patron;
        $this->actAs($actor);

        return app(CorrectSupplierAccount::class)->handle($actor, $purchase, $amount, $reason, $key ?? (string) Str::uuid());
    }

    private function correctCost(Device $device, int $cost, array $data = []): void
    {
        $this->actAs($this->patron);
        app(CorrectDevice::class)->handle($this->patron, $device, $data + [
            'phone_model_id' => $device->phone_model_id, 'imei' => $device->imei,
            'condition' => $device->condition->value, 'acquisition_cost' => $cost,
        ]);
    }

    /** Avoir noté par un retour (Task 7) : écrit directement, sous le verrou de la boutique. */
    private function creditNote(int $amount): void
    {
        $this->actAs($this->patron);
        DB::transaction(function () use ($amount) {
            Shop::whereKey($this->a->id)->lockForUpdate()->firstOrFail();
            SupplierAccount::creditEntry($this->a->id, $this->grossiste->id, SupplierEntryType::Avoir, -$amount, $this->grossiste, $this->patron);
        });
    }

    private function deviceOf(Purchase $purchase): Device
    {
        return Device::withoutGlobalScopes()->where('purchase_id', $purchase->id)->sole();
    }

    private function credit(?Shop $shop = null): int
    {
        return SupplierAccount::credit(($shop ?? $this->a)->id, $this->grossiste->id);
    }

    /** @return array<string, array{label: string, old: string, new: string}> */
    private function journal(string $description): array
    {
        $log = Activity::withoutGlobalScopes()->where('log_name', 'fournisseur')->where('description', $description)->sole();
        $this->assertSame($this->a->id, $log->shop_id);

        return collect(ActivityPresenter::changes('fournisseur', $log->properties->all()))->keyBy('label')->all();
    }

    private function assertRefused(string $field, callable $call, ?string $message = null): void
    {
        $counts = fn () => [
            SupplierPayment::withoutGlobalScopes()->count(), SupplierLedgerEntry::withoutGlobalScopes()->count(),
            CashMovement::withoutGlobalScopes()->count(), Activity::withoutGlobalScopes()->count(),
        ];
        $before = $counts();

        try {
            $call();
            $this->fail('Une StockRuleViolation était attendue.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors);
            if ($message !== null) {
                $this->assertSame($message, $e->errors[$field]);
            }
        }
        $this->assertSame($before, $counts());
    }

    private function assertForbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Une AuthorizationException était attendue.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_annulation_caisse_rentre_l_argent(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000, ['due_on' => '2026-12-23']);
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 100000);
        $payment = $this->payFromCash(100000, CashPlace::Coffre);
        $this->travelTo('2026-12-26 09:00:00');

        $this->assertRefused('reason', fn () => $this->cancel($payment, null, ' '));
        $this->assertRefused('reason', fn () => $this->cancel($payment, null, null));
        $this->assertFalse(CancelSupplierPayment::allowed($this->gerantA, $payment));
        $this->assertForbidden(fn () => $this->cancel($payment, null, 'Erreur', $this->gerantA));
        $this->assertTrue(CancelSupplierPayment::allowed($this->patron, $payment));

        $cancellation = $this->cancel($payment, CashPlace::Tiroir, ' Saisi deux fois ')->fresh();

        $this->assertSame(
            [SupplierPaymentKind::Annulation, $payment->id, SupplierPaymentSource::Caisse, 100000, '2026-12-26', 'Saisi deux fois', $this->patron->id],
            [$cancellation->kind, $cancellation->cancels_id, $cancellation->source, $cancellation->amount, $cancellation->paid_on->toDateString(), $cancellation->note, $cancellation->user_id],
        );
        $line = $cancellation->cashMovement;
        $this->assertSame([100000, CashMovementType::AnnulationFournisseur, CashPlace::Tiroir], [$line->amount, $line->type, $line->place]);
        $this->assertSame([100000, 0], [$this->drawer($this->a)['especes'], $this->safe($this->a)['especes']]);
        $this->assertSame([100000, 0], [$purchase->remaining(), $purchase->paid()]);
        $this->assertSame('2026-12-23', $purchase->fresh()->due_on->toDateString());
        $entry = $cancellation->ledgerEntries()->withoutGlobalScopes()->sole();
        $this->assertSame([SupplierEntryType::Annulation, 100000, $purchase->id], [$entry->type, $entry->amount, $entry->purchase_id]);

        $rows = $this->journal('Paiement annulé');
        $this->assertSame([fcfa(0), fcfa(100000)], [$rows['Solde du compte']['old'], $rows['Solde du compte']['new']]);
        $this->assertSame('Saisi deux fois', $rows['Motif']['new']);

        $this->assertFalse(CancelSupplierPayment::allowed($this->patron, $payment));
        $this->assertFalse(CancelSupplierPayment::allowed($this->patron, $cancellation));
        $this->assertRefused('payment', fn () => $this->cancel($payment));
        $this->assertRefused('payment', fn () => $this->cancel($cancellation));
        $this->assertAccountsHold();
    }

    public function test_annulation_mobile_money_dans_le_lieu_d_origine_sur_les_memes_factures(): void
    {
        $first = $this->purchaseOf($this->grossiste, 60000, ['due_on' => '2027-01-05']);
        $second = $this->purchaseOf($this->grossiste, 60000, ['due_on' => '2027-01-10']);
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Wave, 100000);
        $payment = $this->payFromCash(100000, CashPlace::Coffre, null, CashBucket::Wave, 'TX1');
        // Le patron consulte une autre boutique : l'annulation reste dans le compte et la caisse de A.
        session([ShopContext::SESSION_KEY => $this->b->id]);

        $cancellation = $this->cancel($payment);

        $this->assertSame([$this->a->id, CashBucket::Wave, 'TX1'], [$cancellation->shop_id, $cancellation->bucket, $cancellation->reference]);
        $this->assertSame(100000, $this->safe($this->a)['wave']);
        $this->assertSame([60000, 60000], [$first->remaining(), $second->remaining()]);
        $this->assertAccountsHold();
    }

    public function test_annulation_avec_un_avoir_disponible(): void
    {
        $first = $this->purchaseOf($this->grossiste, 100000, ['due_on' => '2027-01-10']);
        $second = $this->purchaseOf($this->grossiste, 50000, ['due_on' => '2027-01-05']);
        $payment = $this->payOutside($first, 100000);
        $this->payOutside($second, 50000);
        $this->creditNote(30000);

        $this->cancel($payment);

        // L'avoir disponible s'impute sur la dette rouverte.
        $this->assertSame([70000, 0, 0], [$first->remaining(), $second->remaining(), $this->credit()]);
        $this->assertAccountsHold();
    }

    public function test_annulation_apres_cloture(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 150000);
        $payment = $this->payFromCash(100000, CashPlace::Tiroir);
        $this->actAs($this->vendeurA);
        $closing = app(CountCash::class)->handle($this->vendeurA, $this->a->id, ['especes' => 50000]);
        $this->actAs($this->gerantA);
        $closing = app(ReviewCashCount::class)->handle($this->gerantA, $closing, true);
        $this->actAs($this->vendeurA);
        $closing = app(CloseCash::class)->handle($this->vendeurA, $closing);
        $frozen = $closing->fresh()->getAttributes();

        $cancellation = $this->cancel($payment);

        $this->assertGreaterThan($closing->movement_mark, $cancellation->cashMovement->id);
        $this->assertSame($frozen, $closing->fresh()->getAttributes());
        $this->assertSame([100000, 50000], [$this->drawer($this->a)['especes'], $this->safe($this->a)['especes']]);
        $this->assertSame(100000, $purchase->remaining());
        $this->assertAccountsHold();
    }

    public function test_annulation_hors_caisse_sans_ligne_de_caisse(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $payment = $this->payOutside($purchase, 40000);

        $cancellation = $this->cancel($payment, CashPlace::Tiroir);

        $this->assertSame(SupplierPaymentSource::HorsCaisse, $cancellation->source);
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->count());
        $this->assertSame(100000, $purchase->remaining());
        $this->assertArrayNotHasKey('Lieu', $this->journal('Paiement annulé'));
        $this->assertAccountsHold();
    }

    public function test_avoir_rembourse(): void
    {
        $this->creditNote(50000);
        $key = (string) Str::uuid();

        $payment = $this->refund(30000, ['key' => $key])->fresh();
        $this->assertSame($payment->id, $this->refund(30000, ['key' => $key])->id);

        $this->assertSame([SupplierPaymentKind::RemboursementAvoir, 30000], [$payment->kind, $payment->amount]);
        $this->assertSame([30000, CashMovementType::RemboursementFournisseur], [$payment->cashMovement->amount, $payment->cashMovement->type]);
        $this->assertSame(30000, $this->drawer($this->a)['especes']);
        $this->assertSame(20000, $this->credit());
        $entry = $payment->ledgerEntries()->withoutGlobalScopes()->sole();
        $this->assertSame([SupplierEntryType::RemboursementAvoir, 30000, null], [$entry->type, $entry->amount, $entry->purchase_id]);
        $rows = $this->journal('Avoir remboursé');
        $this->assertSame([fcfa(-50000), fcfa(-20000)], [$rows['Solde du compte']['old'], $rows['Solde du compte']['new']]);

        $this->assertRefused('amount', fn () => $this->refund(25000), 'Avoir disponible : '.fcfa(20000).'.');
        $this->assertRefused('amount', fn () => $this->refund('10.5'));
        $this->assertRefused('reference', fn () => $this->refund(1000, ['bucket' => CashBucket::Wave]));
        $this->assertRefused('place', fn () => $this->refund(1000, ['place' => null]));
        $this->assertRefused('note', fn () => $this->refund(1000, ['note' => str_repeat('a', 256)]));
        $this->assertAccountsHold();
    }

    public function test_droits_de_l_avoir_rembourse(): void
    {
        $this->creditNote(50000);
        $outside = ['source' => SupplierPaymentSource::HorsCaisse, 'place' => null];
        $this->gerantB->givePermissionTo('fournisseurs.payer');

        $this->assertForbidden(fn () => $this->refund(1000, $outside));
        $this->assertForbidden(fn () => $this->refund(1000, ['actor' => $this->vendeurA]));
        $this->assertForbidden(fn () => $this->refund(1000, ['actor' => $this->gerantB]));
        $this->vendeurA->givePermissionTo('fournisseurs.payer');
        $this->assertForbidden(fn () => $this->refund(1000, ['actor' => $this->vendeurA, 'place' => CashPlace::Coffre]));

        $payment = $this->refund(50000, [...$outside, 'actor' => $this->patron, 'paidOn' => '2026-12-20']);

        $this->assertSame('2026-12-20', $payment->paid_on->toDateString());
        $this->assertSame([0, 0], [CashMovement::withoutGlobalScopes()->count(), $this->credit()]);
        $this->assertAccountsHold();
    }

    public function test_annulation_d_un_avoir_rembourse(): void
    {
        $this->creditNote(50000);
        $payment = $this->refund(50000);
        $this->assertSame(0, $this->credit());

        // Le coffre est vide : l'argent ne peut pas en ressortir.
        $this->assertRefused('amount', fn () => $this->cancel($payment, CashPlace::Coffre));

        $cancellation = $this->cancel($payment);

        $this->assertSame([-50000, CashMovementType::AnnulationFournisseur], [$cancellation->cashMovement->amount, $cancellation->cashMovement->type]);
        $this->assertSame([0, 50000], [$this->drawer($this->a)['especes'], $this->credit()]);
        $this->assertAccountsHold();
    }

    public function test_correction_du_prix_d_un_appareil(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 200000);
        $this->payOutside($purchase, 200000);
        $device = $this->deviceOf($purchase);

        $this->correctCost($device, 150000);
        // Fiche lue avant la première correction : la différence se calcule sur la valeur en base.
        $this->correctCost($device, 150000);

        $this->assertSame([200000, -50000, 0], [$purchase->fresh()->total, $purchase->corrections(), $purchase->remaining()]);
        $this->assertSame(50000, $this->credit());
        $this->assertSame(150000, $device->fresh()->acquisition_cost);
        $stock = Activity::withoutGlobalScopes()->where('log_name', 'stock')->sole();
        $this->assertSame(['acquisition_cost' => 200000], $stock->properties['old']);
        $rows = $this->journal('Compte corrigé');
        $this->assertSame([fcfa(0), fcfa(-50000)], [$rows['Solde du compte']['old'], $rows['Solde du compte']['new']]);
        $this->assertAccountsHold();
    }

    public function test_correction_a_la_hausse_rouvre_la_facture_avec_une_nouvelle_date_limite(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 200000, ['due_on' => '2026-12-23']);
        $this->payOutside($purchase, 200000);
        $this->travelTo('2026-12-30 10:00:00');

        $this->correctCost($this->deviceOf($purchase), 210000);

        $this->assertSame(10000, $purchase->remaining());
        $this->assertSame('2027-01-29', $purchase->fresh()->due_on->toDateString());
        $this->assertAccountsHold();
    }

    public function test_correction_d_un_appareil_transfere_va_au_compte_de_la_boutique_d_achat(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 200000);
        $device = $this->deviceOf($purchase);
        $this->actAs($this->patron);
        $transfer = app(SendTransfer::class)->handle($this->patron, [
            'from_shop_id' => $this->a->id, 'to_shop_id' => $this->b->id, 'idempotency_key' => (string) Str::uuid(), 'imeis' => [$device->imei],
        ]);
        app(ReceiveTransfer::class)->handle($this->patron, $transfer, []);
        session([ShopContext::SESSION_KEY => $this->b->id]);

        $this->correctCost($device->fresh(), 150000);

        $this->assertSame($this->b->id, Device::withoutGlobalScopes()->findOrFail($device->id)->shop_id);
        $this->assertSame(150000, SupplierAccount::balance($this->grossiste->id, $this->a->id));
        $this->assertSame(0, SupplierAccount::balance($this->grossiste->id, $this->b->id));
        // Le journal « stock » suit l'appareil (B), le journal « fournisseur » suit le compte (A).
        $this->assertSame($this->b->id, Activity::withoutGlobalScopes()->where('log_name', 'stock')->sole()->shop_id);
        $this->journal('Compte corrigé');
        $this->assertAccountsHold();
    }

    public function test_correction_sans_effet_sur_le_compte(): void
    {
        $tradeIn = $this->deviceIn($this->a, ['origin' => DeviceOrigin::Troc]);
        $this->correctCost($tradeIn, 150000);
        $this->assertSame(150000, $tradeIn->fresh()->acquisition_cost);
        $this->assertSame(0, SupplierLedgerEntry::withoutGlobalScopes()->count());

        // Couleur seule : le prix ne change pas, la dette non plus.
        $purchase = $this->purchaseOf($this->grossiste, 200000);
        $this->correctCost($this->deviceOf($purchase), 200000, ['color' => 'Noir']);

        $this->assertSame(1, SupplierLedgerEntry::withoutGlobalScopes()->count());
        $this->assertSame(0, Activity::withoutGlobalScopes()->where('description', 'Compte corrigé')->count());
        $this->assertAccountsHold();
    }

    public function test_correction_de_compte(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $stock = StockMovement::withoutGlobalScopes()->count();
        $key = (string) Str::uuid();

        $entry = $this->correct($purchase, 20000, ' Prix mal saisi ', $key)->fresh();
        $this->assertSame($entry->id, $this->correct($purchase, 20000, 'Prix mal saisi', $key)->id);

        $this->assertSame([SupplierEntryType::Correction, 20000, 'Prix mal saisi', $purchase->id], [$entry->type, $entry->amount, $entry->reason, $entry->purchase_id]);
        $this->assertTrue($entry->document->is($purchase));
        $this->assertSame([120000, 20000], [$purchase->remaining(), $purchase->corrections()]);
        $rows = $this->journal('Compte corrigé');
        $this->assertSame([fcfa(100000), fcfa(120000)], [$rows['Solde du compte']['old'], $rows['Solde du compte']['new']]);
        $this->assertSame('Prix mal saisi', $rows['Motif']['new']);

        $this->correct($purchase, -20000);
        $this->assertSame(100000, $purchase->remaining());

        foreach ([0, '10.5', 'abc', null] as $amount) {
            $this->assertRefused('amount', fn () => $this->correct($purchase, $amount));
        }
        $this->assertRefused('reason', fn () => $this->correct($purchase, 1000, ' '));
        $this->assertFalse(CorrectSupplierAccount::allowed($this->gerantA));
        $this->assertForbidden(fn () => $this->correct($purchase, 1000, 'Erreur', null, $this->gerantA));

        $this->assertSame(100000, $purchase->fresh()->total);
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->count());
        $this->assertSame($stock, StockMovement::withoutGlobalScopes()->count());
        $this->assertAccountsHold();
    }

    public function test_correction_apres_un_avoir_note_a_tort(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->creditNote(60000);
        $this->assertSame(40000, $purchase->remaining());

        $this->correct($purchase, 60000, 'Avoir noté à tort');

        $this->assertSame([100000, 0], [$purchase->remaining(), $this->credit()]);
        $this->assertAccountsHold();
    }

    public function test_correction_ne_descend_pas_sous_zero(): void
    {
        $message = 'La correction dépasse le montant de la facture.';
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->assertRefused('amount', fn () => $this->correct($purchase, -200000), $message);
        $this->assertRefused('amount', fn () => $this->correct($purchase, -100001), $message);

        $this->correct($purchase, -100000);
        $this->assertSame([0, -100000, 0], [$purchase->remaining(), $purchase->corrections(), $this->credit()]);
        $this->assertRefused('amount', fn () => $this->correct($purchase, -1), $message);

        // Même plancher par le prix d'achat : rien ne change, ni la fiche, ni le compte.
        $device = $this->deviceOf($purchase);
        $this->assertRefused('acquisition_cost', fn () => $this->correctCost($device, 90000, ['color' => 'Noir']), $message);
        $this->assertSame([100000, $device->color], [$device->fresh()->acquisition_cost, $device->fresh()->color]);

        // Le plancher est la valeur de la facture, pas son reste dû : payée, elle peut encore baisser.
        $paid = $this->purchaseOf($this->grossiste, 100000);
        $this->payOutside($paid, 100000);
        $this->correct($paid, -20000);
        $this->assertSame([0, 20000], [$paid->remaining(), $this->credit()]);
        $this->assertRefused('amount', fn () => $this->correct($paid, -80001), $message);
        $this->assertAccountsHold();
    }

    public function test_prix_corrige_sous_le_plancher_rendu_sur_le_champ(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->correct($purchase, -100000);
        $device = $this->deviceOf($purchase);

        $this->put(route('appareils.update', $device), [
            'phone_model_id' => $device->phone_model_id, 'imei' => $device->imei, 'condition' => $device->condition->value, 'acquisition_cost' => 90000,
        ])->assertSessionHasErrors(['acquisition_cost' => 'La correction dépasse le montant de la facture.']);
        $this->assertSame(100000, $device->fresh()->acquisition_cost);
    }

    public function test_journal_nomme_une_facture_sans_numero(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 200000);
        $this->correctCost($this->deviceOf($purchase), 150000);

        $this->assertSame("Sans numéro (n° {$purchase->id})", $this->journal('Compte corrigé')['Facture']['new']);
    }
}
