<?php

namespace Tests\Feature;

use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

class PurchaseSettlementTest extends TestCase
{
    use BuildsSuppliers, RefreshDatabase;

    private Supplier $grossiste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
        $this->gerantA->givePermissionTo('stock.acheter', 'fournisseurs.payer');
        $this->grossiste = $this->supplier(['name' => 'Grossiste Adjamé']);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);
    }

    /** Facture d'un appareil à $cost, boutique A, réglée selon $settlement. */
    private function buy(int $cost, ?array $settlement, ?User $actor = null, array $overrides = []): Purchase
    {
        return $this->purchaseOf(
            $this->grossiste,
            $cost,
            $overrides + ($settlement === null ? [] : ['settlement' => $settlement]),
            $actor ?? $this->gerantA,
        );
    }

    /** Règlement en espèces depuis le tiroir ; $with remplace ou ajoute des champs. */
    private function cash(string $mode, array $with = []): array
    {
        return $with + ['mode' => $mode, 'source' => 'caisse', 'place' => 'tiroir', 'bucket' => 'especes'];
    }

    private function creditNote(int $amount): void
    {
        $this->actAs($this->patron);
        DB::transaction(function () use ($amount) {
            Shop::whereKey($this->a->id)->lockForUpdate()->firstOrFail();
            SupplierAccount::creditEntry($this->a->id, $this->grossiste->id, SupplierEntryType::Avoir, -$amount, $this->grossiste, $this->patron);
        });
    }

    private function payments(): int
    {
        return SupplierPayment::withoutGlobalScopes()->count();
    }

    private function counts(): array
    {
        return [
            Purchase::withoutGlobalScopes()->count(), Device::withoutGlobalScopes()->count(),
            StockMovement::withoutGlobalScopes()->count(), SupplierPayment::withoutGlobalScopes()->count(),
            SupplierLedgerEntry::withoutGlobalScopes()->count(), CashMovement::withoutGlobalScopes()->count(),
        ];
    }

    private function assertNothingWritten(string $field, callable $call, ?string $message = null): void
    {
        $before = $this->counts();

        try {
            $call();
            $this->fail('Une StockRuleViolation était attendue.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors, $e->getMessage());
            if ($message !== null) {
                $this->assertSame($message, $e->errors[$field]);
            }
        }
        $this->assertSame($before, $this->counts());
    }

    public function test_sans_reglement_la_facture_est_a_credit(): void
    {
        $purchase = $this->buy(150000, null);

        $this->assertSame(150000, $purchase->remaining());
        $this->assertSame(0, $this->payments());
        $this->assertAccountsHold();
    }

    public function test_paye_en_entier(): void
    {
        $purchase = $this->buy(415000, $this->cash('entier'));

        $this->assertSame(0, $purchase->remaining());
        $line = CashMovement::withoutGlobalScopes()->where('source_type', 'supplier_payment')->sole();
        $this->assertSame(-415000, $line->amount);
        $this->assertSame(85000, $this->drawer($this->a)['especes']);
        $this->assertNull(SupplierPayment::withoutGlobalScopes()->sole()->idempotency_key);
        $this->assertAccountsHold();
    }

    public function test_paye_en_partie(): void
    {
        $purchase = $this->buy(415000, $this->cash('partiel', ['amount' => 150000]));

        $this->assertSame(265000, $purchase->remaining());
        $this->assertSame(150000, $purchase->paid());
        $this->assertAccountsHold();
    }

    public function test_montant_superieur_au_total_refuse_sans_rien_ecrire(): void
    {
        $this->assertNothingWritten(
            'settlement.amount',
            fn () => $this->buy(150000, $this->cash('partiel', ['amount' => 150001])),
            'Reste à payer : '.fcfa(150000).'.',
        );
        $this->assertAccountsHold();
    }

    public function test_un_montant_partiel_nul_est_refuse(): void
    {
        $this->assertNothingWritten('settlement.amount', fn () => $this->buy(150000, $this->cash('partiel', ['amount' => 0])));
        $this->assertNothingWritten('settlement.amount', fn () => $this->buy(150000, $this->cash('partiel')));
        $this->assertAccountsHold();
    }

    public function test_caisse_insuffisante_n_enregistre_rien(): void
    {
        $this->assertNothingWritten('settlement.amount', fn () => $this->buy(500001, $this->cash('entier')));
        $this->assertAccountsHold();
    }

    public function test_reference_et_lieu_manquants_n_enregistrent_rien(): void
    {
        $this->assertNothingWritten('settlement.reference', fn () => $this->buy(1000, $this->cash('entier', ['bucket' => 'wave'])));
        $this->assertNothingWritten('settlement.place', fn () => $this->buy(1000, $this->cash('entier', ['place' => null])));
        $this->assertAccountsHold();
    }

    public function test_avoir_utilise_avant_le_paiement(): void
    {
        $this->creditNote(100000);

        $purchase = $this->buy(150000, $this->cash('entier'));

        $this->assertSame(0, $purchase->remaining());
        $this->assertSame(50000, SupplierPayment::withoutGlobalScopes()->sole()->amount);
        $this->assertSame(450000, $this->drawer($this->a)['especes']);
        $this->assertAccountsHold();
    }

    public function test_avoir_superieur_au_total_aucun_paiement(): void
    {
        $this->creditNote(200000);

        // Rien à payer : ni paiement, ni référence exigée.
        $purchase = $this->buy(150000, $this->cash('entier', ['bucket' => 'wave']));

        $this->assertSame(0, $purchase->remaining());
        $this->assertSame(0, $this->payments());
        $this->assertSame(50000, SupplierAccount::credit($this->a->id, $this->grossiste->id));
        $this->assertNothingWritten(
            'settlement.amount',
            fn () => $this->buy(20000, $this->cash('partiel', ['amount' => 1000])),
            'Rien à payer sur cette facture, avoir déduit : choisissez « Payée en entier » ou « À crédit ».',
        );
        $this->assertAccountsHold();
    }

    public function test_montant_partiel_superieur_au_reste_apres_avoir(): void
    {
        $this->creditNote(100000);

        $this->assertNothingWritten(
            'settlement.amount',
            fn () => $this->buy(150000, $this->cash('partiel', ['amount' => 60000])),
            'Reste à payer : '.fcfa(50000).'.',
        );
        $this->assertAccountsHold();
    }

    public function test_l_action_refuse_qui_n_a_pas_le_droit(): void
    {
        $this->gerantA->revokePermissionTo('fournisseurs.payer');
        $before = $this->counts();
        $refused = function (array $settlement) {
            try {
                $this->buy(1000, $settlement);
                $this->fail('Une AuthorizationException était attendue.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        };

        $refused($this->cash('entier'));
        $this->gerantA->givePermissionTo('fournisseurs.payer');
        $refused($this->cash('entier', ['source' => 'hors_caisse', 'place' => null]));
        $this->gerantA->revokePermissionTo('caisse.coffre');
        $refused($this->cash('entier', ['place' => 'coffre']));

        $this->assertSame($before, $this->counts());
        $this->assertAccountsHold();
    }

    public function test_hors_caisse_par_le_patron(): void
    {
        $purchase = $this->buy(150000, ['mode' => 'entier', 'source' => 'hors_caisse', 'bucket' => 'especes', 'paid_on' => '2026-12-22'], $this->patron);

        $payment = SupplierPayment::withoutGlobalScopes()->sole();
        $this->assertSame(SupplierPaymentSource::HorsCaisse, $payment->source);
        $this->assertSame('2026-12-22', $payment->paid_on->toDateString());
        $this->assertSame(0, $purchase->remaining());
        $this->assertSame(500000, $this->drawer($this->a)['especes']);
        $this->assertAccountsHold();
    }

    public function test_double_envoi_un_seul_paiement(): void
    {
        $key = (string) Str::uuid();
        $first = $this->buy(150000, $this->cash('entier'), overrides: ['idempotency_key' => $key]);
        $second = $this->buy(150000, $this->cash('entier'), overrides: ['idempotency_key' => $key]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $this->payments());
        $this->assertSame(350000, $this->drawer($this->a)['especes']);
        $this->assertAccountsHold();
    }

    private function payload(array $settlement, array $overrides = []): array
    {
        return $overrides + [
            'supplier_id' => $this->grossiste->id,
            'invoice_number' => 'F-001',
            'purchased_on' => '2026-12-23',
            'idempotency_key' => (string) Str::uuid(),
            'devices' => [['phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => '490154203237518', 'condition' => 'occasion', 'acquisition_cost' => '110 000']],
            'settlement' => $settlement,
        ];
    }

    public function test_sans_droit_de_payer_a_credit_seulement(): void
    {
        $this->gerantA->revokePermissionTo('fournisseurs.payer');
        $this->actingAs($this->gerantA)->get('/arrivages/nouveau')->assertSee('Enregistrée à crédit.')->assertDontSee('Payée en entier');

        $this->post('/arrivages', $this->payload($this->cash('entier')))->assertSessionHasErrors('settlement.mode');
        $this->assertSame(0, Purchase::withoutGlobalScopes()->count());

        $this->post('/arrivages', $this->payload(['mode' => 'credit']))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->payments());
        $this->assertAccountsHold();
    }

    public function test_hors_caisse_a_l_arrivage_patron_seul(): void
    {
        $settlement = $this->cash('partiel', ['source' => 'hors_caisse', 'place' => '', 'amount' => '10 000']);

        $this->actingAs($this->gerantA)->get('/arrivages/nouveau')->assertSee('Payée en entier')->assertDontSee('value="hors_caisse"', false);
        $this->post('/arrivages', $this->payload($settlement))->assertSessionHasErrors('settlement.source');
        $this->assertSame(0, Purchase::withoutGlobalScopes()->count());

        // Patron en vue « toutes » : la boutique vient du formulaire, en texte.
        $this->actingAs($this->patron)->get('/arrivages/nouveau')->assertSee('value="hors_caisse"', false);
        $this->post('/arrivages', $this->payload($settlement, ['shop_id' => (string) $this->b->id]))->assertSessionHasNoErrors();

        $this->assertSame(10000, SupplierPayment::withoutGlobalScopes()->sole()->amount);
        $this->assertSame(100000, Purchase::withoutGlobalScopes()->sole()->remaining());
        $this->assertAccountsHold();
    }

    public function test_le_coffre_demande_le_droit_au_coffre(): void
    {
        $this->gerantA->revokePermissionTo('caisse.coffre');

        $this->actingAs($this->gerantA)->get('/arrivages/nouveau')->assertDontSee('value="coffre"', false);
        $this->post('/arrivages', $this->payload($this->cash('entier', ['place' => 'coffre'])))->assertSessionHasErrors('settlement.place');
        $this->assertSame(0, Purchase::withoutGlobalScopes()->count());
        $this->assertAccountsHold();
    }

    public function test_un_reglement_refuse_garde_la_saisie_et_le_jeton(): void
    {
        $payload = $this->payload($this->cash('partiel', ['amount' => '200000']));

        $page = $this->actingAs($this->gerantA)->from('/arrivages/nouveau')->followingRedirects()->post('/arrivages', $payload);
        $this->assertSame(0, Purchase::withoutGlobalScopes()->count());

        $page->assertSee('Reste à payer : '.fcfa(110000).'.')
            ->assertSee('"idempotencyKey":"'.$payload['idempotency_key'].'"', false)
            ->assertSee('"mode":"partiel"', false)
            ->assertSee('Rien n\'a été enregistré', false);
        $this->assertAccountsHold();
    }

    public function test_les_champs_du_paiement_sont_ignores_a_credit(): void
    {
        $this->actingAs($this->gerantA)
            ->post('/arrivages', $this->payload($this->cash('credit', ['amount' => '-3', 'paid_on' => 'x'])))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $this->payments());
        $this->assertAccountsHold();
    }

    public function test_l_avoir_disponible_n_est_dans_la_page_que_si_les_montants_sont_visibles(): void
    {
        $this->gerantA->revokePermissionTo('fournisseurs.payer');
        $autre = $this->supplier();
        $this->creditNote(70707);
        DB::transaction(fn () => SupplierAccount::creditEntry($this->b->id, $autre->id, SupplierEntryType::Avoir, -33333, $autre, $this->patron));
        $inA = "\"{$this->a->id}\":{\"{$this->grossiste->id}\":70707}";

        $this->actingAs($this->gerantA)->get('/arrivages/nouveau')
            ->assertSee('"credits":null', false)
            ->assertDontSee('70707')
            ->assertDontSee('Avoir utilisé');

        $this->gerantA->givePermissionTo('marges.voir');
        $this->actingAs($this->gerantA->refresh())->get('/arrivages/nouveau')
            ->assertSee('"credits":{'.$inA.'}', false)
            ->assertSee('Avoir utilisé')
            ->assertDontSee('33333');

        $this->actingAs($this->patron)->get('/arrivages/nouveau')
            ->assertSee($inA, false)
            ->assertSee("\"{$this->b->id}\":{\"{$autre->id}\":33333}", false);
        $this->assertAccountsHold();
    }
}
