<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Shop;
use App\Models\User;
use App\Support\Settings;
use App\Support\ShopContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\ScopedThing;
use Tests\TestCase;

/**
 * Corrections issues de la revue de fin d'étape 1.
 */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private Shop $a;

    private Shop $b;

    private User $patron;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, SettingsSeeder::class]);
        $this->a = Shop::factory()->create();
        $this->b = Shop::factory()->create();
        $this->patron = User::factory()->patron()->create();
    }

    public function test_run_as_filtre_et_ecrit_dans_la_boutique_donnee_sans_utilisateur(): void
    {
        ScopedThing::createTable();
        ScopedThing::create(['shop_id' => $this->a->id, 'label' => 'A']);
        ScopedThing::create(['shop_id' => $this->b->id, 'label' => 'B']);

        $labels = app(ShopContext::class)->runAs($this->b->id, fn () => ScopedThing::pluck('label')->all());
        $created = app(ShopContext::class)->runAs($this->b->id, fn () => ScopedThing::create(['label' => 'tâche']));

        $this->assertSame(['B'], $labels);
        $this->assertSame($this->b->id, $created->shop_id);
    }

    public function test_le_contexte_ne_relit_pas_la_boutique_a_chaque_requete_filtree(): void
    {
        $this->actingAs($this->patron);
        $context = app(ShopContext::class);
        $context->select($this->a->id);
        $context->shopId();

        DB::enableQueryLog();
        for ($i = 0; $i < 5; $i++) {
            app(ShopContext::class)->shopId();
            app(ShopContext::class)->shop();
        }
        $shopQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '`shops`'))->count();

        $this->assertSame(0, $shopQueries);
    }

    public function test_reactiver_un_gerant_refuse_si_la_boutique_a_deja_un_gerant_actif(): void
    {
        $ancien = User::factory()->gerant($this->a)->inactive()->create();
        User::factory()->gerant($this->a)->create();

        $this->actingAs($this->patron)
            ->patch("/utilisateurs/{$ancien->id}/activation")
            ->assertSessionHasErrors('general');

        $this->assertFalse($ancien->fresh()->is_active);
    }

    public function test_modifier_la_boutique_b_en_consultant_a_journalise_dans_b(): void
    {
        $this->actingAs($this->patron);
        app(ShopContext::class)->select($this->a->id);

        $this->b->update(['address' => 'Nouvelle adresse B']);

        $log = Activity::withoutGlobalScopes()->where('log_name', 'boutiques')->where('event', 'updated')->firstOrFail();
        $this->assertSame($this->b->id, $log->shop_id);
    }

    public function test_modifier_un_vendeur_de_b_en_consultant_a_journalise_dans_b(): void
    {
        $vendeur = User::factory()->vendeur($this->b)->create();
        $this->actingAs($this->patron);
        app(ShopContext::class)->select($this->a->id);

        $vendeur->update(['name' => 'Nom corrigé']);

        $log = Activity::withoutGlobalScopes()->where('log_name', 'comptes')->where('event', 'updated')->firstOrFail();
        $this->assertSame($this->b->id, $log->shop_id);
    }

    public function test_les_reglages_et_le_changement_de_boutique_consultee_ne_portent_aucune_boutique(): void
    {
        $this->actingAs($this->patron);
        app(ShopContext::class)->select($this->a->id);

        app(Settings::class)->set('remise_plafond_pct', 7);
        $this->post('/boutique-consultee', ['shop_id' => $this->b->id]);

        $this->assertNull(Activity::withoutGlobalScopes()->where('log_name', 'reglages')->firstOrFail()->shop_id);
        $this->assertNull(Activity::withoutGlobalScopes()->where('log_name', 'contexte')->firstOrFail()->shop_id);
    }

    public function test_en_production_une_requete_http_est_redirigee_vers_https(): void
    {
        $this->app['env'] = 'production';

        $this->get('http://nonke.test/connexion')
            ->assertStatus(301)
            ->assertRedirect('https://nonke.test/connexion');
    }

    public function test_hors_production_http_reste_accepte(): void
    {
        $this->get('http://nonke.test/connexion')->assertOk();
    }
}
