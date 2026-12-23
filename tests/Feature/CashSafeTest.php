<?php

namespace Tests\Feature;

use App\Actions\Cash\AdjustCash;
use App\Actions\Cash\CollectSafe;
use App\Actions\Cash\MoveSafeToDrawer;
use App\Actions\Cash\RecordExpense;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\CashCollection;
use App\Models\CashMovement;
use App\Support\ShopContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class CashSafeTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    public function test_le_vendeur_ne_touche_pas_au_coffre(): void
    {
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 50000);
        $this->vendeurA->givePermissionTo('caisse.sortie');

        try {
            app(RecordExpense::class)->handle($this->vendeurA, $this->a->id, CashPlace::Coffre, CashBucket::Especes, 1000, 'Test', null);
            $this->fail('Dépense depuis le coffre acceptée.');
        } catch (AuthorizationException) {
        }
        $this->assertFalse(MoveSafeToDrawer::allowed($this->vendeurA, $this->a->id));
        $this->expectException(AuthorizationException::class);
        app(MoveSafeToDrawer::class)->handle($this->vendeurA, $this->a->id, CashBucket::Especes, 1000, null, null);
    }

    public function test_passage_coffre_vers_tiroir(): void
    {
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 50000);

        app(MoveSafeToDrawer::class)->handle($this->gerantA, $this->a->id, CashBucket::Especes, 20000, 'Monnaie', null);

        $this->assertSame(30000, $this->safe($this->a)['especes']);
        $this->assertSame(20000, $this->drawer($this->a)['especes']);
        $this->assertTrue(Activity::where('log_name', 'caisse')->exists());

        try {
            app(MoveSafeToDrawer::class)->handle($this->gerantA, $this->a->id, CashBucket::Especes, 60000, null, null);
            $this->fail('Passage trop grand accepté.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('amount', $e->errors);
        }
        $this->assertSame(30000, $this->safe($this->a)['especes']);
    }

    public function test_mobile_money_exige_une_reference(): void
    {
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Wave, 10000);

        try {
            app(MoveSafeToDrawer::class)->handle($this->gerantA, $this->a->id, CashBucket::Wave, 5000, null, ' ');
            $this->fail('Référence absente acceptée.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('reference', $e->errors);
        }

        app(MoveSafeToDrawer::class)->handle($this->gerantA, $this->a->id, CashBucket::Wave, 5000, null, 'TX123');
        $this->assertSame(5000, $this->drawer($this->a)['wave']);
        $this->assertSame('TX123', CashMovement::where('type', CashMovementType::VersTiroir)->value('reference'));
    }

    public function test_collecte_par_le_patron_seul_vide_le_coffre(): void
    {
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 100000);
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Orange, 20000);

        $this->assertFalse(CollectSafe::allowed($this->gerantA, $this->a->id));
        try {
            app(CollectSafe::class)->handle($this->gerantA, $this->a->id, ['especes' => 100000, 'orange' => 20000], null);
            $this->fail('Collecte par un gérant acceptée.');
        } catch (AuthorizationException) {
        }

        $collection = app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 100000, 'orange' => 20000], null);

        $this->assertSame(0, array_sum($this->safe($this->a)));
        $this->assertSame(100000, $collection->expected['especes']);
        $this->assertSame(2, CashMovement::where('type', CashMovementType::Collecte)->count());
        $this->assertSame(0, CashMovement::where('type', CashMovementType::EcartCollecte)->count());
    }

    public function test_collecte_avec_ecart_exige_une_note(): void
    {
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 100000);

        try {
            app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 98000], null);
            $this->fail('Écart sans note accepté.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('note', $e->errors);
        }
        $this->assertSame(100000, $this->safe($this->a)['especes']);

        app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 98000], 'Billet manquant');

        $this->assertSame(0, $this->safe($this->a)['especes']);
        $this->assertSame(-2000, (int) CashMovement::where('type', CashMovementType::EcartCollecte)->value('amount'));
        $this->assertSame(1, CashCollection::count());
    }

    public function test_depense_libre_patron_motif_obligatoire(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 10000);

        try {
            app(RecordExpense::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 3000, ' ', null);
            $this->fail('Dépense sans motif acceptée.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('reason', $e->errors);
        }

        $movement = app(RecordExpense::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 3000, 'Café', null);
        $this->assertSame(-3000, $movement->amount);
        $this->assertSame(CashMovementType::Depense, $movement->type);
        $this->assertSame(7000, $this->drawer($this->a)['especes']);

        $this->expectException(AuthorizationException::class);
        app(RecordExpense::class)->handle($this->gerantA, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 1000, 'Café', null);
    }

    public function test_ajustement_patron_seul_peut_rendre_negatif(): void
    {
        $this->assertFalse(AdjustCash::allowed($this->gerantA, $this->a->id));

        $movement = app(AdjustCash::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, -5000, 'Erreur de saisie');

        $this->assertSame(CashMovementType::Ajustement, $movement->type);
        $this->assertSame(-5000, $this->drawer($this->a)['especes']);

        try {
            app(AdjustCash::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 0, 'Rien');
            $this->fail('Ajustement nul accepté.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('amount', $e->errors);
        }
        try {
            app(AdjustCash::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 100, '');
            $this->fail('Ajustement sans motif accepté.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('reason', $e->errors);
        }

        $this->expectException(AuthorizationException::class);
        app(AdjustCash::class)->handle($this->gerantA, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 100, 'x');
    }

    public function test_depense_rejouee_avec_le_meme_jeton_ecrit_une_fois(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 10000);
        $key = (string) Str::uuid();

        $first = app(RecordExpense::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 3000, 'Café', null, $key);
        $again = app(RecordExpense::class)->handle($this->patron, $this->a->id, CashPlace::Tiroir, CashBucket::Especes, 3000, 'Café', null, $key);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, CashMovement::where('type', CashMovementType::Depense)->count());
        $this->assertSame(7000, $this->drawer($this->a)['especes']);
        $this->assertSame(1, Activity::where('log_name', 'caisse')->where('description', 'Dépense enregistrée')->count());
    }

    public function test_passage_coffre_rejoue_avec_le_meme_jeton_ecrit_une_fois(): void
    {
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 50000);
        $key = (string) Str::uuid();

        app(MoveSafeToDrawer::class)->handle($this->gerantA, $this->a->id, CashBucket::Especes, 20000, 'Monnaie', null, $key);
        app(MoveSafeToDrawer::class)->handle($this->gerantA, $this->a->id, CashBucket::Especes, 20000, 'Monnaie', null, $key);

        $this->assertSame(30000, $this->safe($this->a)['especes']);
        $this->assertSame(20000, $this->drawer($this->a)['especes']);
        $this->assertSame(1, CashMovement::where('type', CashMovementType::VersTiroir)->count());
    }

    public function test_ajustement_rejoue_avec_le_meme_jeton_ecrit_une_fois(): void
    {
        $key = (string) Str::uuid();

        $first = app(AdjustCash::class)->handle($this->patron, $this->a->id, CashPlace::Coffre, CashBucket::Especes, 100000, 'Fonds de départ', $key);
        $again = app(AdjustCash::class)->handle($this->patron, $this->a->id, CashPlace::Coffre, CashBucket::Especes, 100000, 'Fonds de départ', $key);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(100000, $this->safe($this->a)['especes']);
    }

    public function test_collecte_rejouee_avec_le_meme_jeton_ecrit_une_fois(): void
    {
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 100000);
        $key = (string) Str::uuid();

        $first = app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 98000], 'Billet manquant', $key);
        $again = app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 98000], 'Billet manquant', $key);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, CashCollection::count());
        $this->assertSame(1, CashMovement::where('type', CashMovementType::EcartCollecte)->count());
        $this->assertSame(0, $this->safe($this->a)['especes']);
    }

    public function test_collecte_refusee_quand_le_coffre_est_vide(): void
    {
        try {
            app(CollectSafe::class)->handle($this->patron, $this->a->id, ['especes' => 0], null);
            $this->fail('Collecte d\'un coffre vide acceptée.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('collected', $e->errors);
        }

        $this->assertSame(0, CashCollection::count());
        $this->assertSame(0, CashMovement::count());
    }

    public function test_les_saisies_de_l_ecran_portent_un_jeton(): void
    {
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 100000);
        $this->actAs($this->patron);
        $this->withSession([ShopContext::SESSION_KEY => $this->a->id]);

        foreach (['/caisse/depense', '/caisse/coffre-vers-tiroir', '/caisse/collecte', '/caisse/ajustement'] as $url) {
            $this->get($url)->assertOk()->assertSee('name="idempotency_key"', false);
        }

        $this->post('/caisse/depense', ['place' => 'coffre', 'bucket' => 'especes', 'amount' => '1000', 'reason' => 'Café'])
            ->assertSessionHasErrors('idempotency_key');

        $key = (string) Str::uuid();
        $expense = ['place' => 'coffre', 'bucket' => 'especes', 'amount' => '1000', 'reason' => 'Café', 'idempotency_key' => $key];
        $this->post('/caisse/depense', $expense)->assertRedirect(route('caisse.index'));
        $this->post('/caisse/depense', $expense)->assertRedirect(route('caisse.index'));
        $this->assertSame(99000, $this->safe($this->a)['especes']);

        $collect = ['collected' => ['especes' => '99000'], 'idempotency_key' => (string) Str::uuid()];
        $this->post('/caisse/collecte', $collect)->assertRedirect(route('caisse.index'));
        $this->post('/caisse/collecte', $collect)->assertRedirect(route('caisse.index'));
        $this->assertSame(1, CashCollection::count());
    }
}
