<?php

namespace Tests\Feature;

use App\Actions\Stock\CorrectDevice;
use App\Actions\Stock\OpenInventory;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\ActivityPresenter;
use App\Support\ShopContext;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

class SupplierPaymentTest extends TestCase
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
    }

    /** Facture de 415 000 enregistrée par le gérant de A. */
    private function purchase(): Purchase
    {
        $model = PhoneModel::factory()->create();

        return $this->purchaseOf($this->grossiste, 0, [
            'invoice_number' => 'F-001',
            'devices' => [
                ['phone_model_id' => $model->id, 'imei' => '490154203237518', 'condition' => 'occasion', 'acquisition_cost' => 200000],
                ['phone_model_id' => $model->id, 'imei' => '356938035643809', 'condition' => 'occasion', 'acquisition_cost' => 200000],
            ],
            'accessories' => [['accessory_id' => Accessory::factory()->create()->id, 'quantity' => 10, 'unit_cost' => 1500]],
        ], $this->gerantA);
    }

    /** Paiement depuis la caisse (tiroir, espèces, par le gérant de A) ; $with remplace un paramètre. */
    private function pay(int $amount, ?Purchase $purchase = null, array $with = []): SupplierPayment
    {
        $actor = $with['actor'] ?? $this->gerantA;
        $this->actAs($actor);

        return app(RecordSupplierPayment::class)->handle(
            $actor, $with['supplier'] ?? $this->grossiste, $with['shop'] ?? $this->a->id,
            $with['source'] ?? SupplierPaymentSource::Caisse,
            array_key_exists('place', $with) ? $with['place'] : CashPlace::Tiroir,
            $with['bucket'] ?? CashBucket::Especes, $amount, $with['reference'] ?? null, $with['paidOn'] ?? null,
            $with['note'] ?? null, $purchase, $with['key'] ?? (string) Str::uuid(),
        );
    }

    private function assertRefused(string $field, callable $call, ?string $message = null): void
    {
        $counts = fn () => [SupplierPayment::withoutGlobalScopes()->count(), SupplierLedgerEntry::withoutGlobalScopes()->count(), CashMovement::withoutGlobalScopes()->count()];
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

    public function test_total_fige_a_l_enregistrement(): void
    {
        $purchase = $this->purchase();
        $this->assertSame(415000, $purchase->total);

        $device = Device::withoutGlobalScopes()->where('imei', '490154203237518')->firstOrFail();
        app(CorrectDevice::class)->handle($this->patron, $device, [
            'phone_model_id' => $device->phone_model_id, 'imei' => $device->imei, 'condition' => 'occasion', 'acquisition_cost' => 150000,
        ]);

        $this->assertSame(415000, $purchase->fresh()->total);
    }

    public function test_paiement_caisse_partiel(): void
    {
        $purchase = $this->purchase();
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 300000);

        // La date saisie est ignorée : un paiement depuis la caisse est daté d'aujourd'hui.
        $payment = $this->pay(300000, null, ['place' => CashPlace::Coffre, 'paidOn' => '2026-12-01', 'note' => ' Reçu signé '])->fresh();

        $this->assertSame([300000, '2026-12-23', 'Reçu signé'], [$payment->amount, $payment->paid_on->toDateString(), $payment->note]);
        $line = $payment->cashMovement;
        $this->assertSame([-300000, CashMovementType::Fournisseur, CashPlace::Coffre], [$line->amount, $line->type, $line->place]);
        $this->assertSame('Paiement fournisseur Grossiste Adjamé', $line->reason);
        $this->assertTrue($line->source->is($payment));
        $this->assertSame(115000, $purchase->remaining());
        $this->assertSame(300000, $purchase->paid());
        $this->assertSame(0, $this->safe($this->a)['especes']);

        $log = Activity::withoutGlobalScopes()->where('description', 'Fournisseur payé')->sole();
        $this->assertSame(['fournisseur', $this->a->id, 'supplier_payment'], [$log->log_name, $log->shop_id, $log->subject_type]);
        $rows = collect(ActivityPresenter::changes('fournisseur', $log->properties->all()))->keyBy('label');
        $this->assertSame('Grossiste Adjamé', $rows['Fournisseur']['new']);
        $this->assertSame([fcfa(415000), fcfa(115000)], [$rows['Solde du compte']['old'], $rows['Solde du compte']['new']]);
        $this->assertAccountsHold();
    }

    public function test_paiement_reparti_sur_trois_arrivages(): void
    {
        $third = $this->purchaseOf($this->grossiste, 100000, ['due_on' => '2027-01-15']);
        $first = $this->purchaseOf($this->grossiste, 100000, ['due_on' => '2027-01-05']);
        $second = $this->purchaseOf($this->grossiste, 100000, ['due_on' => '2027-01-10']);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 300000);

        $payment = $this->pay(250000);

        $this->assertSame([0, 0, 50000], [$first->remaining(), $second->remaining(), $third->remaining()]);
        $entries = SupplierLedgerEntry::withoutGlobalScopes()->where('type', SupplierEntryType::Paiement)->orderBy('id')->get();
        $this->assertSame([-100000, -100000, -50000], $entries->pluck('amount')->all());
        $this->assertSame([$payment->id], $entries->pluck('document_id')->unique()->values()->all());
        $this->assertSame(1, CashMovement::withoutGlobalScopes()->where('type', CashMovementType::Fournisseur)->count());
        $this->assertAccountsHold();

        $this->assertRefused('amount', fn () => $this->pay(50001), 'Reste à payer : '.fcfa(50000).'.');
    }

    public function test_paiement_sur_un_arrivage_choisi(): void
    {
        $old = $this->purchaseOf($this->grossiste, 100000, ['due_on' => '2026-12-24']);
        $recent = $this->purchaseOf($this->grossiste, 80000, ['due_on' => '2027-01-20']);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 300000);

        $this->assertRefused('amount', fn () => $this->pay(80001, $recent), 'Reste à payer : '.fcfa(80000).'.');
        $this->pay(80000, $recent);

        $this->assertSame([100000, 0], [$old->remaining(), $recent->remaining()]);
        $this->assertAccountsHold();
    }

    public function test_facture_d_un_autre_compte_refusee(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $otherSupplier = $this->purchaseOf($this->supplier(), 100000);
        $otherShop = $this->purchaseOf($this->grossiste, 100000, ['shop_id' => $this->b->id]);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 300000);

        foreach ([$otherSupplier, $otherShop] as $purchase) {
            $this->assertRefused('purchase_id', fn () => $this->pay(1000, $purchase));
        }
        // Sans facture choisie, la dette de B ne compte pas dans le compte de A.
        $this->assertRefused('amount', fn () => $this->pay(100001), 'Reste à payer : '.fcfa(100000).'.');
        $this->assertAccountsHold();
    }

    public function test_paiement_perime_refuse(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 300000);
        $this->pay(60000, $purchase);

        $this->assertRefused('amount', fn () => $this->pay(50000, $purchase), 'Reste à payer : '.fcfa(40000).'.');

        $this->assertSame(40000, $purchase->remaining());
        $this->assertAccountsHold();
    }

    public function test_hors_caisse_reserve_au_patron_sans_ligne_de_caisse(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $outside = ['actor' => $this->patron, 'source' => SupplierPaymentSource::HorsCaisse, 'place' => null];

        $payment = $this->pay(30000, $purchase, [...$outside, 'paidOn' => '2026-12-20'])->fresh();
        $this->assertSame('2026-12-20', $payment->paid_on->toDateString());
        $this->assertNull($payment->cashMovement);
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->count());
        $this->assertSame(70000, $purchase->remaining());
        $this->assertSame('2026-12-23', $this->pay(10000, $purchase, $outside)->paid_on->toDateString());

        $this->assertRefused('paid_on', fn () => $this->pay(1000, $purchase, [...$outside, 'paidOn' => '2026-12-24']));
        $this->assertRefused('paid_on', fn () => $this->pay(1000, $purchase, [...$outside, 'paidOn' => '2026-02-31']));
        $this->assertAccountsHold();

        $this->assertFalse(RecordSupplierPayment::allowed($this->gerantA, $this->a->id, SupplierPaymentSource::HorsCaisse));
        $this->expectException(AuthorizationException::class);
        $this->pay(1000, $purchase, ['source' => SupplierPaymentSource::HorsCaisse, 'place' => null]);
    }

    public function test_argent_insuffisant(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 40000);

        $this->assertRefused('amount', fn () => $this->pay(50000, $purchase));
        $this->assertRefused('place', fn () => $this->pay(10000, $purchase, ['place' => null]));
        $this->assertRefused('amount', fn () => $this->pay(0, $purchase));

        $this->assertSame(100000, $purchase->remaining());
        $this->assertSame(40000, $this->drawer($this->a)['especes']);
        $this->assertAccountsHold();
    }

    public function test_mobile_money_sans_reference(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Wave, 100000);

        $this->assertRefused('reference', fn () => $this->pay(50000, $purchase, ['bucket' => CashBucket::Wave]));
        $this->assertRefused('reference', fn () => $this->pay(50000, $purchase, [
            'actor' => $this->patron, 'source' => SupplierPaymentSource::HorsCaisse, 'place' => null, 'bucket' => CashBucket::Wave, 'reference' => ' ',
        ]));

        $payment = $this->pay(50000, $purchase, ['bucket' => CashBucket::Wave, 'reference' => 'TX1'])->fresh();
        $this->assertSame([CashBucket::Wave, 'TX1'], [$payment->bucket, $payment->reference]);
        $this->assertAccountsHold();
    }

    public function test_coffre_exige_caisse_coffre(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 500000);
        $user = User::factory()->vendeur($this->a)->create();
        $user->givePermissionTo('fournisseurs.payer');

        $this->assertTrue(RecordSupplierPayment::allowed($user, $this->a->id, SupplierPaymentSource::Caisse, CashPlace::Tiroir));
        $this->assertFalse(RecordSupplierPayment::allowed($user, $this->a->id, SupplierPaymentSource::Caisse, CashPlace::Coffre));
        $this->expectException(AuthorizationException::class);
        $this->pay(1000, $purchase, ['actor' => $user, 'place' => CashPlace::Coffre]);
    }

    public function test_double_envoi(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);
        $key = (string) Str::uuid();

        // Le second envoi, au-dessus du nouveau reste (0), rend le premier paiement au lieu d'une erreur.
        $one = $this->pay(100000, $purchase, ['key' => $key]);
        $two = $this->pay(100000, $purchase, ['key' => $key]);

        $this->assertSame($one->id, $two->id);
        $this->assertSame(1, SupplierPayment::withoutGlobalScopes()->count());
        $this->assertSame(0, $purchase->remaining());
        $this->assertSame(400000, $this->drawer($this->a)['especes']);
        $this->assertAccountsHold();
    }

    public function test_payer_sans_caisse_sortie(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 100000);
        $payer = User::factory()->vendeur($this->a)->create();
        $payer->givePermissionTo('fournisseurs.payer');
        $buyer = User::factory()->vendeur($this->a)->create();
        $buyer->givePermissionTo('stock.acheter');
        $this->assertFalse($payer->can('caisse.sortie'));

        $this->pay(50000, $purchase, ['actor' => $payer]);
        $this->assertSame(50000, $purchase->remaining());
        $this->assertAccountsHold();

        $this->gerantB->givePermissionTo('fournisseurs.payer');
        $this->assertFalse(RecordSupplierPayment::allowed($this->gerantB, $this->a->id));
        $this->expectException(AuthorizationException::class);
        $this->pay(1000, $purchase, ['actor' => $buyer]);
    }

    public function test_paiement_permis_pendant_un_inventaire(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);
        app(OpenInventory::class)->handle($this->gerantA, $this->a->id);

        $this->pay(50000, $purchase);

        $this->assertSame(50000, $purchase->paid());
        $this->assertAccountsHold();
    }

    public function test_patron_qui_consulte_une_autre_boutique_paie_le_bon_compte(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000, ['shop_id' => $this->b->id]);
        $this->cashIn($this->b, CashPlace::Tiroir, CashBucket::Especes, 100000);
        session([ShopContext::SESSION_KEY => $this->a->id]);

        $payment = $this->pay(100000, null, ['actor' => $this->patron, 'shop' => $this->b->id]);

        $this->assertSame($this->b->id, $payment->shop_id);
        $this->assertSame(0, $purchase->remaining());
        $this->assertSame(0, SupplierAccount::balance($this->grossiste->id));
        $this->assertAccountsHold();
    }

    public function test_ecran_arrivage(): void
    {
        $purchase = $this->purchase();
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);
        $url = route('arrivages.show', $purchase);
        $post = fn (int $amount) => $this->post(route('arrivages.pay', $purchase), [
            'place' => 'tiroir', 'bucket' => 'especes', 'amount' => $amount, 'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->actAs($this->gerantA);
        $post(100000)->assertRedirect($url);
        $this->assertSame(100000, $purchase->paid());
        $post(400000)->assertSessionHasErrors(['amount' => 'Reste à payer : '.fcfa(315000).'.']);
        // Reste et paiements, mais aucun prix ligne par ligne sans marges.voir.
        $this->get($url)->assertOk()->assertSee('Payer le fournisseur')->assertSee(fcfa(315000))->assertSee('Payée en partie')
            ->assertDontSee(fcfa(200000))->assertDontSee(fcfa(1500));
        $this->get(route('caisse.index'))->assertOk()->assertSee('Paiement fournisseur Grossiste Adjamé')
            ->assertSee(route('paiements-fournisseur.show', SupplierPayment::withoutGlobalScopes()->sole()));

        $buyer = User::factory()->vendeur($this->a)->create();
        $buyer->givePermissionTo('stock.acheter');
        foreach ([$buyer, $this->vendeurA] as $user) {
            $this->actAs($user);
            $this->get($url)->assertOk()->assertDontSee('Paiement du fournisseur')->assertDontSee('Payer le fournisseur')->assertDontSee('FCFA');
            $post(1000)->assertForbidden();
        }

        $this->actAs($this->patron);
        $this->get($url)->assertOk()->assertSee(fcfa(200000));
        $this->assertSame(100000, $purchase->paid());
        $this->assertAccountsHold();
    }
}
