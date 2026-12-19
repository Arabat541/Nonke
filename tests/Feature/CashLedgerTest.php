<?php

namespace Tests\Feature;

use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\CancelSale;
use App\Actions\Sales\CollectSale;
use App\Actions\Sales\ReviewDiscount;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\PaymentKind;
use App\Exceptions\StockRuleViolation;
use App\Models\CashMovement;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class CashLedgerTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    private function paidSale(?User $actor = null, ?Shop $shop = null): Sale
    {
        // L'appareil se crée sous l'acteur de la vente (un vendeur écrit toujours dans sa boutique).
        $this->actAs($actor ?? $this->vendeurA);
        $phone = $this->deviceIn($shop ?? $this->a, ['status' => DeviceStatus::PretAVendre]);

        return $this->sell([
            'imeis' => [$phone->imei],
            'payments' => [
                ['method' => 'especes', 'amount' => 200000],
                ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'WAVE-'.$phone->id, 'amount' => 50000],
            ],
        ], $actor);
    }

    /** Écrit dans le registre comme une action : transaction, verrou de la boutique d'abord. */
    private function write(Shop $shop, CashBucket $bucket, int $amount, CashMovementType $type): CashMovement
    {
        return DB::transaction(function () use ($shop, $bucket, $amount, $type) {
            Shop::whereKey($shop->id)->lockForUpdate()->firstOrFail();

            return Cash::write($shop->id, CashPlace::Tiroir, $bucket, $amount, $type, $this->patron, null, 'Test');
        });
    }

    public function test_une_vente_payee_ecrit_une_ligne_de_caisse_par_paiement(): void
    {
        $sale = $this->paidSale();

        $drawer = $this->drawer($this->a);
        $this->assertSame(200000, $drawer['especes']);
        $this->assertSame(50000, $drawer['wave']);
        $this->assertSame(0, $drawer['orange']);
        $this->assertSame(['especes', 'orange', 'mtn', 'moov', 'wave'], array_keys($drawer));
        $this->assertSame(0, array_sum($this->safe($this->a)));

        $lines = CashMovement::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertCount(2, $lines);
        foreach ($lines as $line) {
            $this->assertSame(CashMovementType::Vente, $line->type);
            $this->assertSame(CashPlace::Tiroir, $line->place);
            $this->assertSame($this->a->id, $line->shop_id);
            $this->assertSame($this->vendeurA->id, $line->user_id);
            $this->assertInstanceOf(Payment::class, $line->source);
            $this->assertSame($sale->id, $line->source->sale_id);
        }
        $this->assertSame('payment', $lines[0]->source_type);
        $this->assertSame(CashBucket::Wave, $lines[1]->bucket);
        $this->assertSame('WAVE-'.$sale->items()->first()->item_id, $lines[1]->reference);
    }

    public function test_une_annulation_ecrit_des_remboursements_dans_le_tiroir(): void
    {
        $sale = $this->paidSale();

        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $sale, 'Erreur de saisie');

        $this->assertSame(0, array_sum(array_map('abs', $this->drawer($this->a))));
        $refunds = CashMovement::withoutGlobalScopes()->where('type', CashMovementType::Remboursement)->get();
        $this->assertCount(2, $refunds);
        $this->assertSame([-200000, -50000], $refunds->sortBy('id')->pluck('amount')->all());
        $this->assertTrue($refunds->every(fn ($line) => $line->place === CashPlace::Tiroir));
    }

    public function test_invariant_paiements_lignes_de_caisse(): void
    {
        $first = $this->paidSale();
        $this->paidSale();

        // Vente en attente (remise au-dessus du plafond), validée puis encaissée.
        $phone = $this->deviceIn($this->a, ['status' => DeviceStatus::PretAVendre]);
        $pending = $this->sell(['imeis' => [$phone->imei], 'discount' => 50000, 'payments' => [
            ['method' => 'mobile_money', 'network' => 'orange', 'reference' => 'OM-1', 'amount' => 200000],
        ]]);
        $this->actAs($this->gerantA);
        $pending = app(ReviewDiscount::class)->handle($this->gerantA, $pending, true, null);
        $this->actAs($this->vendeurA);
        app(CollectSale::class)->handle($this->vendeurA, $pending, [
            ['method' => 'especes', 'amount' => 150000],
            ['method' => 'mobile_money', 'network' => 'mtn', 'reference' => 'MTN-1', 'amount' => 50000],
        ]);

        // Vente en attente abandonnée : aucun paiement.
        $other = $this->deviceIn($this->a, ['status' => DeviceStatus::PretAVendre]);
        $abandoned = $this->sell(['imeis' => [$other->imei], 'discount' => 50000]);
        $this->actAs($this->gerantA);
        app(AbandonSale::class)->handle($this->gerantA, $abandoned);

        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $first, 'Client mécontent');
        $this->paidSale($this->vendeurB, $this->b);

        $payments = Payment::withoutGlobalScopes()->get();
        $this->assertGreaterThanOrEqual(9, $payments->count());
        $this->assertSame($payments->count(), CashMovement::withoutGlobalScopes()->count());

        foreach ($payments as $payment) {
            $lines = CashMovement::withoutGlobalScopes()
                ->where('source_type', 'payment')->where('source_id', $payment->id)->get();
            $this->assertCount(1, $lines, "Paiement {$payment->id}");
            $line = $lines->first();
            $signed = $payment->kind === PaymentKind::Remboursement ? -$payment->amount : $payment->amount;
            $this->assertSame($signed, $line->amount);
            $this->assertSame(CashBucket::of($payment->method, $payment->network), $line->bucket);
            $this->assertSame($payment->shop_id, $line->shop_id);
            $this->assertSame($payment->reference, $line->reference);
        }
    }

    public function test_annulation_refusee_si_le_tiroir_manque_affiche_le_message(): void
    {
        $sale = $this->paidSale();
        // Les espèces ont quitté le tiroir (correction du patron) : le remboursement ne peut plus en sortir.
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, -150000);

        $this->actAs($this->patron);
        $this->from(route('ventes.show', $sale))
            ->patch(route('ventes.cancel', $sale), ['reason' => 'Client revenu'])
            ->assertRedirect(route('ventes.show', $sale))
            ->assertSessionHasErrors('amount');

        $message = "Il n'y a que ".fcfa(50000).' en espèces dans le tiroir.';
        $this->from(route('ventes.show', $sale))->followingRedirects()
            ->patch(route('ventes.cancel', $sale), ['reason' => 'Client revenu'])
            ->assertOk()
            ->assertSee($message);
        $this->assertSame('payee', $sale->fresh()->status->value);
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->where('type', CashMovementType::Remboursement)->count());
    }

    public function test_une_ligne_de_caisse_ne_se_modifie_ni_ne_se_supprime(): void
    {
        $this->paidSale();
        $line = CashMovement::withoutGlobalScopes()->first();

        try {
            $line->update(['amount' => 1]);
            $this->fail('Modification acceptée');
        } catch (LogicException) {
        }

        try {
            $line->delete();
            $this->fail('Suppression acceptée');
        } catch (LogicException) {
        }

        $this->assertSame(200000, $line->fresh()->amount);
    }

    public function test_sortie_refusee_si_la_poche_passerait_sous_zero(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 20000);

        try {
            $this->write($this->a, CashBucket::Especes, -50000, CashMovementType::Depense);
            $this->fail('Sortie acceptée');
        } catch (StockRuleViolation $e) {
            $this->assertSame(
                "Il n'y a que ".fcfa(20000).' en espèces dans le tiroir. Prenez-les dans le coffre ou passez de l\'argent du coffre au tiroir.',
                $e->errors['amount'],
            );
        }

        // Wave vide : refusé même si les espèces suffisent.
        try {
            $this->write($this->a, CashBucket::Wave, -10000, CashMovementType::Depense);
            $this->fail('Sortie Wave acceptée');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('amount', $e->errors);
        }

        $this->assertSame(20000, $this->drawer($this->a)['especes']);
        $this->assertSame(0, $this->drawer($this->a)['wave']);

        // Exactement le solde : accepté. Un montant nul : refusé.
        $this->write($this->a, CashBucket::Especes, -20000, CashMovementType::Depense);
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->expectException(StockRuleViolation::class);
        $this->write($this->a, CashBucket::Especes, 0, CashMovementType::Ajustement);
    }

    public function test_la_regle_du_solde_relit_sous_verrou(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 20000);

        $this->write($this->a, CashBucket::Especes, -15000, CashMovementType::Depense);

        try {
            $this->write($this->a, CashBucket::Especes, -15000, CashMovementType::Depense);
            $this->fail('Seconde sortie acceptée');
        } catch (StockRuleViolation) {
        }

        $this->assertSame(5000, $this->drawer($this->a)['especes']);
        $this->assertSame(5000, Cash::available($this->a->id, CashPlace::Tiroir, CashBucket::Especes));
    }

    public function test_un_ecart_peut_rendre_un_solde_negatif(): void
    {
        $this->write($this->a, CashBucket::Especes, -5000, CashMovementType::EcartCloture);

        $this->assertSame(-5000, $this->drawer($this->a)['especes']);
        $this->assertTrue(CashMovementType::EcartCollecte->bypassesBalance());
        $this->assertTrue(CashMovementType::Ajustement->bypassesBalance());
        $this->assertFalse(CashMovementType::Depense->bypassesBalance());
    }

    public function test_nouveaux_droits(): void
    {
        $gerant = User::factory()->gerant($this->a)->create();
        $this->assertTrue($gerant->can('caisse.coffre'));
        $this->assertFalse($gerant->can('caisse.collecter'));
        $this->assertFalse($gerant->can('caisse.ajuster'));
        $this->assertFalse($this->vendeurA->can('caisse.coffre'));
        $this->assertTrue($this->patron->can('caisse.collecter'));

        $this->actAs($this->patron);
        $this->get(route('utilisateurs.droits.edit', $gerant))
            ->assertOk()
            ->assertSee('Collecter le coffre')
            ->assertDontSee('value="caisse.collecter"', false)
            ->assertDontSee('value="caisse.ajuster"', false)
            ->assertSee('value="caisse.coffre"', false);

        $this->put(route('utilisateurs.droits.update', $gerant), ['permissions' => ['caisse.coffre', 'caisse.collecter', 'caisse.ajuster']])
            ->assertRedirect();
        $gerant = $gerant->fresh();
        $this->assertTrue($gerant->can('caisse.coffre'));
        $this->assertFalse($gerant->can('caisse.collecter'));
        $this->assertFalse($gerant->can('caisse.ajuster'));
    }

    public function test_un_vendeur_de_a_ne_lit_pas_la_caisse_de_b(): void
    {
        $this->paidSale();
        $this->paidSale($this->vendeurB, $this->b);
        $this->assertSame(4, CashMovement::withoutGlobalScopes()->count());

        $this->actAs($this->vendeurA);
        $this->assertSame(2, CashMovement::count());
        $this->assertSame(0, CashMovement::where('shop_id', $this->b->id)->count());
    }
}
