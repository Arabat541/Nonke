<?php

namespace Tests\Feature;

use App\Actions\Cash\AdjustCash;
use App\Actions\Cash\CloseCash;
use App\Actions\Cash\CountCash;
use App\Actions\Cash\ReviewCashCount;
use App\Enums\CashBucket;
use App\Enums\CashClosingStatus;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\CashClosing;
use App\Models\CashMovement;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class CashClosingTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    /** Vente payée en boutique A : espèces, et mobile money Orange si donné. */
    private function paidSale(int $cash, int $orange = 0): Sale
    {
        $this->actAs($this->vendeurA);
        $phone = $this->deviceIn($this->a, ['status' => DeviceStatus::PretAVendre, 'sale_price' => $cash + $orange]);
        $payments = [['method' => 'especes', 'amount' => $cash]];
        if ($orange > 0) {
            $payments[] = ['method' => 'mobile_money', 'network' => 'orange', 'reference' => 'OM-'.$phone->id, 'amount' => $orange];
        }

        return $this->sell(['imeis' => [$phone->imei], 'payments' => $payments]);
    }

    private function countCash(array $counted, ?string $note = null, ?User $actor = null): CashClosing
    {
        $actor ??= $this->vendeurA;
        $this->actAs($actor);

        return app(CountCash::class)->handle($actor, $this->a->id, $counted, $note);
    }

    private function review(CashClosing $closing, bool $approve, ?string $note = null, ?User $actor = null): CashClosing
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(ReviewCashCount::class)->handle($actor, $closing, $approve, $note);
    }

    private function close(CashClosing $closing, ?User $actor = null): CashClosing
    {
        $actor ??= $this->vendeurA;
        $this->actAs($actor);

        return app(CloseCash::class)->handle($actor, $closing);
    }

    /** Sortie du tiroir comme une action : transaction, verrou de la boutique d'abord. */
    private function takeFromDrawer(int $amount): void
    {
        DB::transaction(function () use ($amount) {
            Shop::whereKey($this->a->id)->lockForUpdate()->firstOrFail();
            Cash::write($this->a->id, CashPlace::Tiroir, CashBucket::Especes, -$amount, CashMovementType::Depense, $this->patron, null, 'Test');
        });
    }

    public function test_le_gerant_ne_compte_pas(): void
    {
        $this->paidSale(100000);

        $this->assertFalse(CountCash::allowed($this->gerantA, $this->a->id));
        $this->assertTrue(CountCash::allowed($this->vendeurA, $this->a->id));
        $this->assertTrue(CountCash::allowed($this->patron, $this->a->id));
        $this->assertFalse(CountCash::allowed($this->vendeurB, $this->a->id));

        $this->expectException(AuthorizationException::class);
        $this->countCash(['especes' => 100000], null, $this->gerantA);
    }

    public function test_le_compteur_ne_verifie_pas_son_comptage(): void
    {
        $this->paidSale(100000);
        $closing = $this->countCash(['especes' => 100000], null, $this->patron);

        $this->assertFalse(ReviewCashCount::allowed($this->patron, $closing));
        $this->assertTrue(ReviewCashCount::allowed($this->gerantA, $closing));
        $this->assertFalse(ReviewCashCount::allowed($this->vendeurA, $closing));
        $this->assertFalse(ReviewCashCount::allowed($this->gerantB, $closing));

        $this->expectException(AuthorizationException::class);
        $this->review($closing, true, null, $this->patron);
    }

    public function test_clore_avant_verification_refuse(): void
    {
        $this->paidSale(100000);
        $closing = $this->countCash(['especes' => 100000]);

        $this->assertFalse(CloseCash::allowed($this->vendeurA, $closing));

        try {
            $this->close($closing);
            $this->fail('La clôture avant vérification devait être refusée.');
        } catch (AuthorizationException) {
        }

        $this->assertSame(0, CashMovement::withoutGlobalScopes()->where('source_type', 'cash_closing')->count());
        $this->assertSame(CashClosingStatus::Comptee, $closing->fresh()->status);
    }

    public function test_comptage_juste_verification_cloture(): void
    {
        $this->paidSale(300000, 40000);

        $closing = $this->countCash(['especes' => 300000, 'orange' => 40000]);
        $this->assertSame(CashClosingStatus::Comptee, $closing->status);
        $this->assertSame(['especes' => 300000, 'orange' => 40000], $closing->expected);
        $this->assertSame(['especes' => 300000, 'orange' => 40000], $closing->counted);
        $this->assertSame(['especes' => 0, 'orange' => 0], $closing->differences);
        $this->assertSame((int) CashMovement::withoutGlobalScopes()->where('shop_id', $this->a->id)->max('id'), $closing->movement_mark);
        $this->assertSame($this->vendeurA->id, $closing->counted_by);

        $closing = $this->review($closing, true);
        $this->assertSame(CashClosingStatus::Verifiee, $closing->status);
        $this->assertSame($this->gerantA->id, $closing->verified_by);

        $closing = $this->close($closing);
        $this->assertSame(CashClosingStatus::Cloturee, $closing->status);
        $this->assertSame($this->vendeurA->id, $closing->closed_by);
        $this->assertNotNull($closing->closed_at);

        $this->assertSame(0, array_sum(array_map('abs', $this->drawer($this->a))));
        $safe = $this->safe($this->a);
        $this->assertSame(300000, $safe['especes']);
        $this->assertSame(40000, $safe['orange']);
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->where('type', CashMovementType::EcartCloture)->count());
        $this->assertNull(CashClosing::open($this->a->id));
        $this->assertSame($closing->movement_mark, CashClosing::lastClosedMark($this->a->id));
    }

    public function test_ecart_exige_une_note_et_est_ecrit(): void
    {
        $this->paidSale(300000);

        try {
            $this->countCash(['especes' => 295000]);
            $this->fail('Un écart sans note devait être refusé.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('note', $e->errors);
        }
        $this->assertSame(0, CashClosing::withoutGlobalScopes()->count());

        $closing = $this->countCash(['especes' => 295000], 'Billet de 5 000 introuvable');
        $this->assertSame(['especes' => -5000], $closing->differences);
        $this->assertSame('Billet de 5 000 introuvable', $closing->note);

        $this->close($this->review($closing, true));

        $gap = CashMovement::withoutGlobalScopes()->where('type', CashMovementType::EcartCloture)->sole();
        $this->assertSame(-5000, $gap->amount);
        $this->assertSame(CashPlace::Tiroir, $gap->place);
        $this->assertSame('cash_closing', $gap->source_type);
        $this->assertSame(295000, $this->safe($this->a)['especes']);
        $this->assertSame(0, $this->drawer($this->a)['especes']);
    }

    public function test_renvoi_au_recomptage(): void
    {
        $this->paidSale(100000);
        $closing = $this->countCash(['especes' => 90000], 'Manque');

        try {
            $this->review($closing, false, '  ');
            $this->fail('Le renvoi sans motif devait être refusé.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('note', $e->errors);
        }

        $closing = $this->review($closing, false, 'Recompter les billets');
        $this->assertSame(CashClosingStatus::ARecompter, $closing->status);
        $this->assertSame('Recompter les billets', $closing->recount_note);
        $this->assertFalse(CloseCash::allowed($this->vendeurA, $closing));

        $this->paidSale(20000);
        $recount = $this->countCash(['especes' => 120000]);

        $this->assertSame($closing->id, $recount->id);
        $this->assertSame(1, CashClosing::withoutGlobalScopes()->count());
        $this->assertSame(CashClosingStatus::Comptee, $recount->status);
        $this->assertSame(['especes' => 120000], $recount->counted);
        $this->assertSame(['especes' => 120000], $recount->expected);
        $this->assertSame(['especes' => 0], $recount->differences);
        $this->assertGreaterThan($closing->movement_mark, $recount->movement_mark);
        $this->assertSame('Recompter les billets', $recount->recount_note);
    }

    public function test_vente_apres_le_comptage_va_dans_la_periode_suivante(): void
    {
        $this->paidSale(100000);
        $closing = $this->countCash(['especes' => 100000]);
        $this->paidSale(10000);

        $this->close($this->review($closing, true));

        $this->assertSame(10000, $this->drawer($this->a)['especes']);
        $this->assertSame(100000, $this->safe($this->a)['especes']);

        // La période suivante part de ce qui est arrivé après le repère, pas du total déjà versé au coffre.
        $next = $this->countCash(['especes' => 10000]);
        $this->assertSame(['especes' => 10000], $next->expected);
        $this->assertSame(['especes' => 0], $next->differences);
    }

    public function test_sortie_du_tiroir_entre_comptage_et_cloture_limitee_a_l_apres_repere(): void
    {
        $this->paidSale(100000);
        $closing = $this->countCash(['especes' => 100000]);

        try {
            $this->takeFromDrawer(20000);
            $this->fail('La sortie devait être refusée : le compté est réservé au coffre.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('amount', $e->errors);
        }

        $this->paidSale(30000);
        $this->takeFromDrawer(20000);

        $this->close($this->review($closing, true));

        $this->assertSame(10000, $this->drawer($this->a)['especes']);
        $this->assertSame(100000, $this->safe($this->a)['especes']);
    }

    public function test_ajustement_negatif_apres_le_comptage_n_empeche_pas_la_cloture(): void
    {
        $this->paidSale(100000);
        $closing = $this->review($this->countCash(['especes' => 100000]), true);

        $this->actAs($this->patron);
        app(AdjustCash::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, -5000, 'Erreur de saisie');

        $this->close($closing);

        $this->assertSame(CashClosingStatus::Cloturee, $closing->fresh()->status);
        $this->assertSame(100000, $this->safe($this->a)['especes']);
        $this->assertSame(-5000, $this->drawer($this->a)['especes']);
    }

    public function test_cloturer_deux_fois_est_sans_effet(): void
    {
        $this->paidSale(100000);
        $verified = $this->review($this->countCash(['especes' => 100000]), true);

        $this->close($verified);
        $again = $this->close($verified);

        $this->assertSame(CashClosingStatus::Cloturee, $again->status);
        $this->assertSame(2, CashMovement::withoutGlobalScopes()->where('source_type', 'cash_closing')->count());
        $this->assertSame(100000, $this->safe($this->a)['especes']);
        $this->assertSame(1, Activity::where('log_name', 'caisse')->where('description', 'Caisse clôturée')->count());

        $this->expectException(LogicException::class);
        $again->fresh()->update(['note' => 'Modifiée']);
    }

    public function test_une_seule_cloture_ouverte_par_boutique(): void
    {
        $this->paidSale(100000);
        $closing = $this->countCash(['especes' => 100000]);

        $this->assertFalse(CountCash::allowed($this->vendeurA, $this->a->id));
        $this->assertTrue(CountCash::allowed($this->patron, $this->b->id));

        try {
            $this->countCash(['especes' => 100000], null, $this->patron);
            $this->fail('Un second comptage ouvert devait être refusé.');
        } catch (AuthorizationException) {
        }

        $this->review($closing, true);
        $this->assertFalse(CountCash::allowed($this->vendeurA, $this->a->id));
        $this->assertSame(1, CashClosing::withoutGlobalScopes()->count());
        $this->assertSame($closing->id, CashClosing::open($this->a->id)->id);
    }

    public function test_journal_caisse(): void
    {
        $this->paidSale(100000);
        $closing = $this->countCash(['especes' => 95000], 'Manque');
        $this->review($closing, false, 'Recompter');
        $closing = $this->countCash(['especes' => 100000]);
        $this->close($this->review($closing, true, null, $this->patron));

        $logs = Activity::withoutGlobalScopes()->where('log_name', 'caisse')->orderBy('id')->get();

        $this->assertSame(
            ['Caisse comptée', 'Caisse renvoyée au recomptage', 'Caisse comptée', 'Caisse vérifiée', 'Caisse clôturée'],
            $logs->pluck('description')->all(),
        );
        foreach ($logs as $log) {
            $this->assertSame($this->a->id, $log->shop_id);
            $this->assertSame('cash_closing', $log->subject_type);
        }
        $this->assertSame(['especes' => -5000], $logs[0]->properties['differences']);
        $this->assertSame('Manque', $logs[0]->properties['note']);
        $this->assertSame('Recompter', $logs[1]->properties['note']);
        $this->assertSame($this->patron->id, $logs[3]->causer_id);
    }
}
