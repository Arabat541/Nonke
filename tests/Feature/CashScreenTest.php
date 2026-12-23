<?php

namespace Tests\Feature;

use App\Actions\Cash\CountCash;
use App\Enums\CashBucket;
use App\Enums\CashClosingStatus;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Models\Activity;
use App\Models\CashClosing;
use App\Models\CashCollection;
use App\Models\CashMovement;
use App\Models\User;
use App\Support\ActivityPresenter;
use App\Support\Navigation;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class CashScreenTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    private function countA(array $counted, ?User $actor = null): CashClosing
    {
        $actor ??= $this->vendeurA;
        $this->actAs($actor);

        return app(CountCash::class)->handle($actor, $actor->shop_id ?? $this->a->id, $counted);
    }

    public function test_le_vendeur_voit_les_mouvements_mais_pas_les_soldes(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 12345);

        $this->actAs($this->vendeurA);
        $this->get('/caisse')->assertOk()
            ->assertSee(fcfa(12345))
            ->assertSee('Fonds de départ (test)')
            ->assertDontSee('Solde du tiroir')
            ->assertSee('Compter la caisse');

        $this->actAs($this->gerantA);
        $this->get('/caisse')->assertOk()->assertSee('Solde du tiroir')->assertSee('Solde du coffre');
    }

    public function test_le_comptage_n_affiche_pas_le_calcule(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 12345);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 1111);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Orange, 5000);

        $this->actAs($this->vendeurA);
        $this->get('/caisse/comptage')->assertOk()
            ->assertSee('name="counted[especes]"', false)
            ->assertSee('name="counted[orange]"', false)
            ->assertDontSee('name="counted[wave]"', false)
            ->assertDontSee(fcfa(13456))
            ->assertDontSee('13456')
            ->assertDontSee(fcfa(12345))
            ->assertDontSee(fcfa(5000));
    }

    public function test_parcours_comptage_verification_cloture_http(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 50000);

        $this->actAs($this->vendeurA);
        $response = $this->post('/caisse/comptage', ['counted' => ['especes' => '50000']]);
        $closing = CashClosing::sole();
        $response->assertRedirect(route('caisse.closings.show', $closing));
        $this->assertSame(CashClosingStatus::Comptee, $closing->status);
        $this->get(route('caisse.closings.show', $closing))->assertOk()->assertSee(fcfa(50000));

        // Le compteur ne vérifie pas son propre comptage.
        $this->get(route('caisse.review', $closing))->assertForbidden();
        $this->post(route('caisse.review', $closing), ['decision' => 'valider'])->assertForbidden();
        // Pas de clôture avant la vérification.
        $this->post(route('caisse.close', $closing))->assertForbidden();

        $this->actAs($this->gerantA);
        $this->get(route('caisse.review', $closing))->assertOk()->assertSee(fcfa(50000));
        $this->post(route('caisse.review', $closing), ['decision' => 'recompter'])->assertSessionHasErrors('note');
        $this->post(route('caisse.review', $closing), ['decision' => 'valider'])
            ->assertRedirect(route('caisse.closings.show', $closing));
        $this->assertSame(CashClosingStatus::Verifiee, $closing->fresh()->status);

        $this->actAs($this->vendeurA);
        $this->post(route('caisse.close', $closing))->assertRedirect(route('caisse.closings.show', $closing));
        $this->assertSame(CashClosingStatus::Cloturee, $closing->fresh()->status);
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->assertSame(50000, $this->safe($this->a)['especes']);

        // Double appui : sans effet.
        $lines = CashMovement::count();
        $this->post(route('caisse.close', $closing))->assertRedirect(route('caisse.closings.show', $closing));
        $this->assertSame($lines, CashMovement::count());
    }

    public function test_renvoi_au_recomptage_puis_recomptage_http(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 20000);
        $closing = $this->countA(['especes' => 20000]);

        $this->actAs($this->gerantA);
        $this->post(route('caisse.review', $closing), ['decision' => 'recompter', 'note' => 'Recompter les billets'])
            ->assertRedirect(route('caisse.closings.show', $closing));
        $this->assertSame(CashClosingStatus::ARecompter, $closing->fresh()->status);

        $this->actAs($this->vendeurA);
        $this->get('/caisse/comptage')->assertOk()->assertSee('Recompter les billets');
        $this->post('/caisse/comptage', ['counted' => ['especes' => '19000']])->assertSessionHasErrors('note');
        $this->post('/caisse/comptage', ['counted' => ['especes' => '19000'], 'note' => 'Billet déchiré'])
            ->assertRedirect(route('caisse.closings.show', $closing));
        $this->assertSame(CashClosingStatus::Comptee, $closing->fresh()->status);
        $this->assertSame(1, CashClosing::count());
    }

    public function test_note_de_plus_de_255_caracteres_refusee_sans_erreur_serveur(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 20000);
        $long = str_repeat('a', 256);

        $this->actAs($this->vendeurA);
        $this->get('/caisse/comptage')->assertOk();
        $this->post('/caisse/comptage', ['counted' => ['especes' => '19000'], 'note' => $long])->assertSessionHasErrors('note');
        $this->assertSame(0, CashClosing::count());

        $closing = $this->countA(['especes' => 20000]);
        $this->actAs($this->gerantA);
        $this->get(route('caisse.review', $closing))->assertOk()->assertSee('maxlength="255"', false)->assertDontSee('maxlength="500"', false);
        $this->post(route('caisse.review', $closing), ['decision' => 'recompter', 'note' => $long])->assertSessionHasErrors('note');
        $this->assertSame(CashClosingStatus::Comptee, $closing->fresh()->status);

        $this->actAs($this->patron);
        $this->withSession([ShopContext::SESSION_KEY => $this->a->id]);
        $this->get('/caisse/collecte')->assertOk()->assertSee('maxlength="255"', false)->assertDontSee('maxlength="500"', false);
        $this->post('/caisse/collecte', ['collected' => ['especes' => '0'], 'note' => $long, 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('note');
    }

    public function test_double_validation_du_comptage_renvoie_a_la_fiche(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 20000);
        $closing = $this->countA(['especes' => 20000]);

        $this->actAs($this->gerantA);
        $this->get(route('caisse.review', $closing))->assertOk()->assertSee('sending', false);
        $this->post(route('caisse.review', $closing), ['decision' => 'valider'])->assertRedirect(route('caisse.closings.show', $closing));
        $this->post(route('caisse.review', $closing), ['decision' => 'valider'])
            ->assertRedirect(route('caisse.closings.show', $closing))
            ->assertSessionHas('status', 'Ce comptage est déjà vérifié.');
        $this->assertSame(CashClosingStatus::Verifiee, $closing->fresh()->status);
        $this->assertSame(1, Activity::where('log_name', 'caisse')->where('description', 'Caisse vérifiée')->count());

        // Sans le droit de vérifier : toujours refusé.
        $this->actAs($this->vendeurA);
        $this->post(route('caisse.review', $closing), ['decision' => 'valider'])->assertForbidden();
    }

    public function test_montants_invalides_refuses(): void
    {
        $this->actAs($this->vendeurA);
        foreach (['-5', '12.5', '', 'abc'] as $bad) {
            $this->post('/caisse/comptage', ['counted' => ['especes' => $bad]])->assertSessionHasErrors('counted.especes');
        }
        $this->post('/caisse/comptage', ['counted' => ['especes' => '0', 'bitcoin' => '5']])->assertSessionHasErrors('counted');
        $this->assertSame(0, CashClosing::count());

        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Wave, 10000);
        $this->actAs($this->patron);
        $this->withSession([ShopContext::SESSION_KEY => $this->a->id]);
        $expense = ['place' => 'tiroir', 'bucket' => 'wave', 'amount' => '1000', 'reason' => 'Crédit téléphone', 'reference' => '', 'idempotency_key' => (string) Str::uuid()];
        $this->post('/caisse/depense', $expense)->assertSessionHasErrors('reference');
        $this->post('/caisse/depense', ['amount' => '12.5', 'reference' => 'W-1'] + $expense)->assertSessionHasErrors('amount');
        $this->post('/caisse/depense', ['bucket' => 'bitcoin'] + $expense)->assertSessionHasErrors('bucket');
        $this->assertSame(0, CashMovement::where('type', CashMovementType::Depense)->count());

        $this->post('/caisse/depense', ['reference' => 'W-1'] + $expense)->assertRedirect(route('caisse.index'));
        $this->assertSame(9000, $this->drawer($this->a)['wave']);
    }

    public function test_patron_vue_toutes_doit_choisir_une_boutique(): void
    {
        $this->actAs($this->patron);
        $this->get('/caisse')->assertOk()->assertSee('Choisissez une boutique')->assertDontSee('Compter la caisse');
        $this->get('/caisse/comptage')->assertOk()->assertSee('Choisissez une boutique')->assertDontSee('name="counted[especes]"', false);
        $this->post('/caisse/comptage', ['counted' => ['especes' => '0']])->assertSessionHasErrors('shop');
        $this->assertSame(0, CashClosing::count());

        $this->withSession([ShopContext::SESSION_KEY => $this->a->id])
            ->get('/caisse')->assertOk()->assertSee('Compter la caisse')->assertSee('Solde du tiroir');
    }

    public function test_accueil_signale_la_caisse_a_verifier(): void
    {
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 5000);
        $closing = $this->countA(['especes' => 5000]);

        $this->actAs($this->gerantA);
        $this->get('/')->assertOk()->assertSee('Caisse à vérifier');
        $this->actAs($this->vendeurA);
        $this->get('/')->assertOk()->assertDontSee('Caisse à vérifier')->assertDontSee('Caisse vérifiée à clôturer');
        $this->actAs($this->gerantB);
        $this->get('/')->assertOk()->assertDontSee('Caisse à vérifier');

        $this->actAs($this->gerantA);
        $this->post(route('caisse.review', $closing), ['decision' => 'valider']);

        $this->actAs($this->vendeurA);
        $this->get('/')->assertOk()->assertSee('Caisse vérifiée à clôturer');
        $this->actAs($this->gerantA);
        $this->get('/')->assertOk()->assertDontSee('Caisse à vérifier');
    }

    public function test_un_vendeur_de_a_n_ouvre_pas_une_cloture_de_b(): void
    {
        $this->cashIn($this->b, CashPlace::Tiroir, CashBucket::Especes, 7000);
        $closing = $this->countA(['especes' => 7000], $this->vendeurB);

        $this->actAs($this->vendeurA);
        $this->get(route('caisse.closings.show', $closing))->assertNotFound();
        $this->get(route('caisse.review', $closing))->assertNotFound();
        $this->post(route('caisse.close', $closing))->assertNotFound();
        $this->get('/caisse')->assertOk()->assertDontSee(fcfa(7000));
    }

    public function test_acces_a_la_caisse_selon_les_droits(): void
    {
        $this->vendeurA->revokePermissionTo('caisse.compter_cloturer');
        $this->actAs($this->vendeurA);
        $this->get('/caisse')->assertForbidden();
        $this->assertNotContains('caisse.index', array_column(Navigation::for($this->vendeurA), 'route'));

        $this->assertContains('caisse.index', array_column(Navigation::for($this->vendeurB), 'route'));
        $this->assertContains('caisse.index', array_column(Navigation::for($this->gerantA), 'route'));

        // Opérations réservées : le vendeur et le gérant n'y ont pas accès par défaut.
        $this->actAs($this->vendeurB);
        $this->get('/caisse/depense')->assertForbidden();
        $this->get('/caisse/coffre-vers-tiroir')->assertForbidden();
        $this->actAs($this->gerantA);
        $this->get('/caisse/coffre-vers-tiroir')->assertOk();
        $this->get('/caisse/collecte')->assertForbidden();
        $this->get('/caisse/ajustement')->assertForbidden();
    }

    public function test_operations_du_coffre_depuis_l_ecran(): void
    {
        $this->actAs($this->patron);
        $this->withSession([ShopContext::SESSION_KEY => $this->a->id]);
        $this->get('/caisse/ajustement')->assertOk()->assertSee('name="amount"', false);
        $this->get('/caisse/depense')->assertOk()->assertSee('name="reference"', false)->assertSee('value="coffre"', false);

        $this->post('/caisse/ajustement', ['place' => 'coffre', 'bucket' => 'especes', 'amount' => '100000', 'reason' => '', 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('reason');
        $this->post('/caisse/ajustement', ['place' => 'coffre', 'bucket' => 'especes', 'amount' => '100000', 'reason' => 'Fonds de départ', 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect(route('caisse.index'));
        $this->assertSame(100000, $this->safe($this->a)['especes']);

        $this->post('/caisse/coffre-vers-tiroir', ['bucket' => 'especes', 'amount' => '200000', 'idempotency_key' => (string) Str::uuid()])->assertSessionHasErrors('amount');
        $this->post('/caisse/coffre-vers-tiroir', ['bucket' => 'especes', 'amount' => '20000', 'reason' => 'Monnaie', 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect(route('caisse.index'));
        $this->assertSame(20000, $this->drawer($this->a)['especes']);

        $this->get('/caisse/collecte')->assertOk()->assertSee(fcfa(80000));
        $this->post('/caisse/collecte', ['collected' => ['especes' => '79000'], 'idempotency_key' => (string) Str::uuid()])->assertSessionHasErrors('note');
        $this->post('/caisse/collecte', ['collected' => ['especes' => '79000'], 'note' => 'Billet manquant', 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect(route('caisse.index'));
        $this->assertSame(0, $this->safe($this->a)['especes']);
        $this->assertSame(1, CashCollection::count());

        $this->get('/caisse')->assertOk()->assertSee('Billet manquant');
    }

    public function test_le_journal_rend_les_lignes_de_caisse(): void
    {
        $rows = ActivityPresenter::changes('caisse', [
            'recount' => false, 'expected' => ['especes' => 10000], 'counted' => ['especes' => 9500],
            'differences' => ['especes' => -500], 'note' => 'Billet manquant',
        ]);
        $this->assertContains(['label' => 'Compté', 'old' => '', 'new' => 'Espèces '.fcfa(9500)], $rows);
        $this->assertContains(['label' => 'Calculé', 'old' => '', 'new' => 'Espèces '.fcfa(10000)], $rows);
        $this->assertContains(['label' => 'Écarts', 'old' => '', 'new' => 'Espèces '.fcfa(-500)], $rows);
        $this->assertContains(['label' => 'Note', 'old' => '', 'new' => 'Billet manquant'], $rows);

        $rows = ActivityPresenter::changes('caisse', ['place' => 'coffre', 'bucket' => 'wave', 'amount' => 3000, 'reason' => 'Loyer']);
        $this->assertContains(['label' => 'Lieu', 'old' => '', 'new' => 'Coffre'], $rows);
        $this->assertContains(['label' => 'Moyen', 'old' => '', 'new' => 'Wave'], $rows);
        $this->assertContains(['label' => 'Montant', 'old' => '', 'new' => fcfa(3000)], $rows);
        $this->assertSame('Caisse', ActivityPresenter::logName('caisse'));
    }
}
