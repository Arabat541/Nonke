<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAccountIsUsable;
use App\Http\Requests\LoginRequest;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\PhoneModel;
use App\Models\ReportExport;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    /** Fiches communes à toutes les boutiques (SPEC) : tout le reste appartient à une boutique. */
    private const SHARED = [Customer::class, Supplier::class, PhoneModel::class, Accessory::class];

    public function test_aucune_route_n_est_ouverte_sans_connexion(): void
    {
        $open = collect(Routes::getRoutes()->getRoutes())
            ->reject(fn (Route $r) => in_array('auth', $r->gatherMiddleware(), true) && in_array(EnsureAccountIsUsable::class, $r->gatherMiddleware(), true))
            ->map->uri()->unique()->sort()->values()->all();

        $this->assertSame(['connexion', 'up'], $open);
    }

    /** Balaye toutes les routes qui désignent une fiche : un gérant muni de tous les droits, d'une autre boutique, n'atteint rien. */
    public function test_aucune_route_ne_donne_la_fiche_d_une_autre_boutique(): void
    {
        Storage::fake('local');
        $this->seed([DatabaseSeeder::class, DemoSeeder::class]);
        $patron = User::role('patron')->firstOrFail();
        ReportExport::unguarded(fn () => ReportExport::forceCreate(['user_id' => $patron->id, 'idempotency_key' => 'k', 'report' => 'stock', 'format' => 'pdf',
            'filters' => [], 'with_costs' => true, 'status' => 'pret', 'expires_at' => now()->addDay()]));
        $intruder = User::factory()->gerant(Shop::factory()->create())->create();
        $intruder->syncPermissions(array_diff(array_keys(config('nonke_permissions.labels')), config('nonke_permissions.patron_only')));

        $checked = 0;
        foreach (Routes::getRoutes()->getRoutes() as $route) {
            $models = collect($route->signatureParameters(['subClass' => Model::class]))
                ->mapWithKeys(fn ($p) => [$p->getName() => $p->getType()->getName()])->only($route->parameterNames());
            if ($models->isEmpty() || $models->every(fn ($class) => in_array($class, self::SHARED, true))) {
                continue;
            }

            $parameters = collect($route->parameterNames())->mapWithKeys(function ($name) use ($models) {
                $class = $models[$name] ?? null;

                return [$name => $class ? $class::withoutGlobalScopes()->first()?->getKey() : 1];
            })->all();
            $this->assertNotContains(null, $parameters, "Aucune fiche d'essai pour {$route->uri()}");

            $method = $route->methods()[0];
            $this->app->forgetScopedInstances();
            $status = $this->actingAs($intruder)->call($method, route($route->getName(), $parameters))->status();
            $this->assertContains($status, [403, 404], "$method {$route->uri()} répond $status");
            $checked++;
        }
        $this->assertGreaterThan(70, $checked);
    }

    public function test_changer_d_adresse_ip_ne_contourne_pas_la_limite_de_connexion(): void
    {
        $this->seed(DatabaseSeeder::class);
        User::factory()->vendeur(Shop::factory()->create())->create(['phone' => '0707070707']);
        $try = fn (int $i, string $password) => $this->withHeader('X-Forwarded-For', "10.0.0.$i")
            ->post('/connexion', ['phone' => '0707070707', 'password' => $password]);

        for ($i = 1; $i <= LoginRequest::MAX_ATTEMPTS_PER_PHONE; $i++) {
            $try($i, 'faux');
        }
        $try(99, 'password')->assertSessionHasErrors('phone');
        $this->assertGuest();

        $this->travel(16)->minutes();
        $try(100, 'password')->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_changer_un_mot_de_passe_ferme_les_sessions_du_compte(): void
    {
        $this->seed(DatabaseSeeder::class);
        $patron = User::factory()->patron()->create();
        $seller = User::factory()->vendeur($shop = Shop::factory()->create())->create();
        foreach ([$seller, $patron] as $i => $user) {
            DB::table('sessions')->insert(['id' => "s$i", 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        }
        $form = ['name' => $seller->name, 'phone' => $seller->phone, 'role' => 'vendeur', 'shop_id' => $shop->id];

        $this->actingAs($patron)->put("/utilisateurs/{$seller->id}", $form + ['password' => '', 'password_confirmation' => '']);
        $this->assertDatabaseHas('sessions', ['id' => 's0']);

        $this->put("/utilisateurs/{$seller->id}", $form + ['password' => 'Mangue-74-verte', 'password_confirmation' => 'Mangue-74-verte'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sessions', ['id' => 's0']);
        $this->assertDatabaseHas('sessions', ['id' => 's1']);
        $log = Activity::withoutGlobalScopes()->where('description', 'Mot de passe changé')->sole();
        $this->assertSame([$shop->id, $patron->id], [$log->shop_id, $log->causer_id]);
        $this->assertStringNotContainsString('Mangue', $log->toJson());
    }

    public function test_les_mots_de_passe_faciles_sont_refuses(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::factory()->patron()->create());
        $form = ['name' => 'Awa', 'phone' => '0707070708', 'role' => 'vendeur', 'shop_id' => Shop::factory()->create()->id];

        foreach (['password', 'Nonke2026!', '12345678', '87654321', '11111111', '0707070708'] as $bad) {
            $this->post('/utilisateurs', $form + ['password' => $bad, 'password_confirmation' => $bad])->assertSessionHasErrors('password');
        }
        $this->post('/utilisateurs', $form + ['password' => 'mangue74', 'password_confirmation' => 'mangue74'])->assertSessionHasNoErrors();
    }

    public function test_le_patron_qui_a_perdu_son_mot_de_passe_le_change_par_commande(): void
    {
        $this->seed(DatabaseSeeder::class);
        $patron = User::factory()->patron()->create(['phone' => '0101010199']);

        $this->artisan('nonke:reset-password', ['phone' => '01 01 01 01 99'])
            ->expectsQuestion("Nouveau mot de passe de {$patron->name} (8 caractères minimum)", 'mangue74')
            ->expectsQuestion('Confirmez le mot de passe', 'mangue74')->assertSuccessful();

        $this->post('/connexion', ['phone' => '0101010199', 'password' => 'mangue74'])->assertRedirect('/');
        $this->artisan('nonke:reset-password', ['phone' => '0999999999'])->assertFailed();
    }

    public function test_chaque_page_porte_les_en_tetes_de_securite(): void
    {
        $response = $this->get('/connexion')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertFalse($response->headers->has('Strict-Transport-Security'));

        $this->app['env'] = 'production';
        $this->get('https://localhost/connexion')->assertHeader('Strict-Transport-Security');
    }

    public function test_les_erreurs_s_affichent_en_francais(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::factory()->vendeur(Shop::factory()->create())->create());

        $this->get('/ventes/999999')->assertNotFound()->assertSee('Page introuvable');
        $this->get('/boutiques')->assertForbidden()->assertSee('Accès refusé');
        foreach ([419 => 'Session expirée', 429 => 'Trop de demandes', 500 => 'Une erreur est survenue', 503 => 'Mise à jour en cours'] as $code => $title) {
            $this->assertStringContainsString($title, view("errors.$code")->render());
        }
    }
}
