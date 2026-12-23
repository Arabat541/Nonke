<?php

namespace Tests\Feature;

use App\Actions\Suppliers\CancelSupplierPayment;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Actions\Suppliers\RefundSupplierCredit;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\CashMovement;
use App\Models\PhoneModel;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

/** Fournisseur payé par la banque (virement ou chèque) : la dette baisse, la caisse ne bouge pas. */
class SupplierBankPaymentTest extends TestCase
{
    use BuildsSuppliers, RefreshDatabase;

    private Supplier $grossiste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-24 10:00:00');
        $this->setUpSales();
        $this->gerantA->givePermissionTo('stock.acheter', 'fournisseurs.payer');
        $this->grossiste = $this->supplier();
    }

    private function bank(Purchase $purchase, int $amount, ?string $reference = 'VIR-1', ?string $paidOn = null, ?CashBucket $bucket = null): SupplierPayment
    {
        $this->actAs($this->patron);

        return app(RecordSupplierPayment::class)->handle(
            $this->patron, $this->grossiste, $this->a->id, SupplierPaymentSource::Banque, null, $bucket, $amount, $reference, $paidOn, null, $purchase, (string) Str::uuid(),
        );
    }

    private function form(array $overrides = []): array
    {
        return $overrides + ['shop_id' => $this->a->id, 'place' => 'banque', 'amount' => 40000, 'reference' => 'CHQ-77', 'idempotency_key' => (string) Str::uuid()];
    }

    private function noCash(): void
    {
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->count());
        $this->assertAccountsHold();
    }

    public function test_reduit_la_dette_sans_toucher_la_caisse(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        // Un moyen envoyé par erreur est ignoré ; la date peut être antérieure.
        $payment = $this->bank($purchase, 60000, ' VIR-2026-12 ', '2026-12-20', CashBucket::Wave)->fresh();

        $this->assertSame(
            [SupplierPaymentSource::Banque, null, null, null, 'VIR-2026-12', '2026-12-20'],
            [$payment->source, $payment->method, $payment->network, $payment->bucket, $payment->reference, $payment->paid_on->toDateString()],
        );
        $this->assertSame(40000, $purchase->remaining());
        $this->assertSame('banque', Activity::where('description', 'Fournisseur payé')->sole()->properties['source']);
        $this->noCash();
    }

    public function test_reference_obligatoire_et_date_jamais_future(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        foreach ([['reference', null, null], ['reference', '  ', null], ['paid_on', 'VIR', '2026-12-25']] as [$field, $reference, $date]) {
            try {
                $this->bank($purchase, 1000, $reference, $date);
                $this->fail('Refus attendu.');
            } catch (StockRuleViolation $e) {
                $this->assertArrayHasKey($field, $e->errors);
            }
        }
        $this->assertSame(0, SupplierPayment::withoutGlobalScopes()->count());
    }

    public function test_reserve_au_patron(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->actAs($this->gerantA);
        $this->assertFalse(RecordSupplierPayment::allowed($this->gerantA, $this->a->id, SupplierPaymentSource::Banque));
        $this->assertFalse(RefundSupplierCredit::allowed($this->gerantA, $this->a->id, SupplierPaymentSource::Banque));

        $this->get(route('fournisseurs.paiements.create', [$this->grossiste, 'place' => 'banque']))->assertOk()->assertDontSee('value="banque"', false);
        $this->get(route('arrivages.show', $purchase))->assertOk()->assertDontSee('Payer par la banque');
        $this->get('/arrivages/nouveau')->assertOk()->assertDontSee('value="banque"', false);
        $this->post(route('fournisseurs.paiements.store', $this->grossiste), $this->form())->assertSessionHasErrors('place');
        $this->post('/arrivages', $this->invoice())->assertSessionHasErrors('settlement.source');
        $this->assertSame(0, SupplierPayment::withoutGlobalScopes()->count());

        // Envoi direct à l'action, sans l'écran.
        $this->expectException(AuthorizationException::class);
        app(RecordSupplierPayment::class)->handle($this->gerantA, $this->grossiste, $this->a->id, SupplierPaymentSource::Banque, null, null, 1000, 'VIR', null, null, $purchase, (string) Str::uuid());
    }

    public function test_payer_depuis_l_ecran(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->actAs($this->patron);
        $this->get(route('arrivages.show', $purchase))->assertSee('Payer par la banque');
        $this->get(route('fournisseurs.paiements.create', [$this->grossiste, 'boutique' => $this->a->id, 'place' => 'banque']))
            ->assertOk()->assertSee('"place":"banque"', false)->assertSee('Référence du virement ou numéro du chèque');

        $store = route('fournisseurs.paiements.store', $this->grossiste);
        $this->post($store, $this->form(['reference' => '']))->assertSessionHasErrors('reference');
        $this->post($store, $this->form(['place' => 'hors_caisse']))->assertSessionHasErrors('bucket');
        $this->post($store, $form = $this->form())->assertSessionHasNoErrors();
        // Rejeu : rien de nouveau, sans annoncer de réussite.
        $this->post($store, ['amount' => 5000] + $form)->assertSessionHas('replayed')->assertSessionMissing('status');

        $payment = SupplierPayment::withoutGlobalScopes()->sole();
        $this->assertSame([40000, 60000], [$payment->amount, $purchase->remaining()]);
        $this->get(route('paiements-fournisseur.show', $payment))->assertOk()->assertSee('CHQ-77')->assertSee('Banque : la caisse ne change pas.')->assertDontSee('Moyen');
        $this->get(route('arrivages.show', $purchase))->assertOk()->assertSee('Banque · CHQ-77');
        $this->get(route('fournisseurs.show', $this->grossiste))->assertOk()->assertSee('Banque');
        $this->get(route('journal.index'))->assertOk()->assertSee('Banque');
        $this->noCash();
    }

    private function invoice(array $settlement = []): array
    {
        return [
            'shop_id' => $this->a->id, 'supplier_id' => $this->grossiste->id, 'purchased_on' => '2026-12-24', 'idempotency_key' => (string) Str::uuid(),
            'devices' => [['phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => '490154203237518', 'condition' => 'occasion', 'acquisition_cost' => 110000]],
            // Le lieu et le moyen restent parfois dans le formulaire : ignorés.
            'settlement' => $settlement + ['mode' => 'entier', 'source' => 'banque', 'place' => '', 'bucket' => 'wave', 'reference' => 'VIR-9', 'paid_on' => '2026-12-23'],
        ];
    }

    public function test_facture_reglee_par_banque(): void
    {
        $this->actAs($this->patron);
        $this->post('/arrivages', $this->invoice(['reference' => '']))->assertSessionHasErrors('settlement.reference');
        $this->assertSame(0, Purchase::withoutGlobalScopes()->count());

        $this->post('/arrivages', $this->invoice())->assertSessionHasNoErrors();
        $payment = SupplierPayment::withoutGlobalScopes()->sole();
        $this->assertSame([SupplierPaymentSource::Banque, null, 110000, '2026-12-23'], [$payment->source, $payment->bucket, $payment->amount, $payment->paid_on->toDateString()]);
        $this->assertSame(0, Purchase::withoutGlobalScopes()->sole()->remaining());
        $this->noCash();
    }

    public function test_annulation_et_avoir_rembourse_par_banque(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $payment = $this->bank($purchase, 100000);
        $this->patch(route('paiements-fournisseur.cancel', $payment), ['reason' => 'Virement rejeté'])->assertSessionHasNoErrors();
        $cancellation = $payment->cancellation()->sole();
        $this->assertSame([SupplierPaymentSource::Banque, null, 'VIR-1'], [$cancellation->source, $cancellation->bucket, $cancellation->reference]);
        $this->assertSame(100000, $purchase->remaining());

        $other = $this->supplier();
        DB::transaction(function () use ($other) {
            Shop::whereKey($this->a->id)->lockForUpdate()->firstOrFail();
            SupplierAccount::creditEntry($this->a->id, $other->id, SupplierEntryType::Avoir, -30000, $other, $this->patron);
        });
        $this->post(route('fournisseurs.avoir.store', $other), $this->form(['amount' => 30000]))->assertSessionHasNoErrors();
        $this->assertSame(0, SupplierAccount::credit($this->a->id, $other->id));

        $refund = SupplierPayment::withoutGlobalScopes()->where('supplier_id', $other->id)->sole();
        app(CancelSupplierPayment::class)->handle($this->patron, $refund, 'Erreur', CashPlace::Coffre);
        $this->assertSame(30000, SupplierAccount::credit($this->a->id, $other->id));
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->count());
    }
}
