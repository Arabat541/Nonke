<?php

namespace Tests\Feature\Auth;

use App\Models\Activity;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        RateLimiter::clear('0707070707|127.0.0.1');
        $this->shop = Shop::factory()->create();
    }

    private function vendeur(array $attrs = []): User
    {
        return User::factory()->vendeur($this->shop)->create(['phone' => '0707070707', ...$attrs]);
    }

    public function test_la_page_de_connexion_s_affiche(): void
    {
        $this->get('/connexion')->assertOk()->assertSee('Connexion');
    }

    public function test_un_visiteur_est_renvoye_vers_la_connexion(): void
    {
        $this->get('/')->assertRedirect('/connexion');
    }

    public function test_connexion_par_telephone_avec_espaces_et_indicatif(): void
    {
        $user = $this->vendeur();

        $this->post('/connexion', ['phone' => '+225 07 07 07 07 07', 'password' => 'password'])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertTrue(Activity::where('log_name', 'connexion')->where('description', 'Connexion réussie')->exists());
    }

    public function test_mauvais_mot_de_passe_refuse_et_journalise(): void
    {
        $this->vendeur();

        $this->from('/connexion')->post('/connexion', ['phone' => '0707070707', 'password' => 'faux'])
            ->assertRedirect('/connexion')
            ->assertSessionHasErrors('phone');

        $this->assertGuest();
        $log = Activity::where('log_name', 'connexion')->where('description', 'Connexion refusée')->first();
        $this->assertNotNull($log);
        $this->assertSame('0707070707', $log->properties['identifiant']);
    }

    public function test_six_tentatives_en_une_minute_sont_bloquees(): void
    {
        $this->vendeur();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/connexion', ['phone' => '0707070707', 'password' => 'faux']);
        }
        $response = $this->post('/connexion', ['phone' => '0707070707', 'password' => 'password']);

        $response->assertSessionHasErrors('phone');
        $this->assertStringContainsString('Trop de tentatives', session('errors')->first('phone'));
        $this->assertGuest();
    }

    public function test_compte_desactive_refuse_a_la_connexion(): void
    {
        $this->vendeur(['is_active' => false]);

        $this->post('/connexion', ['phone' => '0707070707', 'password' => 'password'])
            ->assertSessionHasErrors('phone');

        $this->assertGuest();
    }

    public function test_compte_desactive_en_cours_de_session_est_deconnecte(): void
    {
        $user = $this->vendeur();
        $this->actingAs($user)->get('/')->assertOk();

        $user->update(['is_active' => false]);

        $this->get('/')->assertRedirect('/connexion');
        $this->assertGuest();
    }

    public function test_vendeur_dune_boutique_archivee_est_deconnecte_et_refuse(): void
    {
        $user = $this->vendeur();
        $this->actingAs($user)->get('/')->assertOk();

        $this->shop->update(['is_active' => false]);

        $this->get('/')->assertRedirect('/connexion');
        $this->assertGuest();

        $this->post('/connexion', ['phone' => '0707070707', 'password' => 'password'])
            ->assertSessionHasErrors('phone');
        $this->assertStringContainsString('boutique', session('errors')->first('phone'));
        $this->assertGuest();
    }

    public function test_deconnexion(): void
    {
        $this->actingAs($this->vendeur())->post('/deconnexion')->assertRedirect('/connexion');
        $this->assertGuest();
    }

    public function test_aucune_route_d_inscription(): void
    {
        $this->get('/register')->assertNotFound();
        $this->get('/inscription')->assertNotFound();
    }
}
