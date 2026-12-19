<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;

    private Shop $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->patron = User::factory()->patron()->create();
        $this->a = Shop::factory()->create();
    }

    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Awa Koné',
            'phone' => '07 22 33 44 55',
            'email' => '',
            'role' => 'vendeur',
            'shop_id' => $this->a->id,
            'password' => 'motdepasse',
            'password_confirmation' => 'motdepasse',
            ...$overrides,
        ];
    }

    public function test_le_patron_cree_un_vendeur_dans_une_boutique(): void
    {
        $this->actingAs($this->patron)->post('/utilisateurs', $this->payload())->assertRedirect();

        $user = User::where('phone', '0722334455')->firstOrFail();
        $this->assertSame($this->a->id, $user->shop_id);
        $this->assertTrue($user->hasRole('vendeur'));
        $this->assertTrue($user->can('caisse.compter_cloturer'));
        $this->assertFalse($user->can('caisse.verifier'));
    }

    public function test_un_vendeur_sans_boutique_est_refuse(): void
    {
        $this->actingAs($this->patron)
            ->post('/utilisateurs', $this->payload(['shop_id' => '']))
            ->assertSessionHasErrors('shop_id');
    }

    public function test_un_vendeur_dans_une_boutique_archivee_est_refuse(): void
    {
        $archived = Shop::factory()->archived()->create();

        $this->actingAs($this->patron)
            ->post('/utilisateurs', $this->payload(['shop_id' => $archived->id]))
            ->assertSessionHasErrors('shop_id');
    }

    public function test_un_patron_avec_une_boutique_est_enregistre_sans_boutique(): void
    {
        $this->actingAs($this->patron)->post('/utilisateurs', $this->payload(['role' => 'patron']));

        $this->assertNull(User::where('phone', '0722334455')->firstOrFail()->shop_id);
    }

    public function test_le_numero_doit_etre_unique_quelle_que_soit_la_saisie(): void
    {
        User::factory()->vendeur($this->a)->create(['phone' => '0722334455']);

        $this->actingAs($this->patron)
            ->post('/utilisateurs', $this->payload(['phone' => '+225 07 22 33 44 55']))
            ->assertSessionHasErrors('phone');
    }

    public function test_deux_gerants_actifs_dans_la_meme_boutique_sont_refuses(): void
    {
        User::factory()->gerant($this->a)->create();

        $this->actingAs($this->patron)
            ->post('/utilisateurs', $this->payload(['role' => 'gerant']))
            ->assertSessionHasErrors('role');
    }

    public function test_modifier_sans_mot_de_passe_garde_l_ancien(): void
    {
        $user = User::factory()->vendeur($this->a)->create();
        $hash = $user->password;

        $this->actingAs($this->patron)
            ->put("/utilisateurs/{$user->id}", $this->payload(['phone' => $user->phone, 'password' => '', 'password_confirmation' => '', 'name' => 'Nouveau nom']))
            ->assertRedirect();

        $this->assertSame('Nouveau nom', $user->fresh()->name);
        $this->assertSame($hash, $user->fresh()->password);
    }

    public function test_changer_le_role_remet_les_droits_par_defaut_du_nouveau_role(): void
    {
        $user = User::factory()->vendeur($this->a)->create();

        $this->actingAs($this->patron)
            ->put("/utilisateurs/{$user->id}", $this->payload(['phone' => $user->phone, 'role' => 'gerant', 'password' => '', 'password_confirmation' => '']));

        $user = $user->fresh();
        $this->assertTrue($user->hasRole('gerant'));
        $this->assertFalse($user->hasRole('vendeur'));
        $this->assertTrue($user->can('caisse.verifier'));
        $this->assertFalse($user->can('caisse.compter_cloturer'));
    }

    public function test_retirer_un_droit_bloque_l_action_et_l_ajouter_l_ouvre(): void
    {
        $user = User::factory()->vendeur($this->a)->create();
        $droits = collect(config('nonke_permissions.defaults.vendeur'))
            ->reject(fn ($d) => $d === 'ventes.vendre')->push('rapports.voir')->values()->all();

        $this->actingAs($this->patron)
            ->put("/utilisateurs/{$user->id}/droits", ['permissions' => $droits])
            ->assertRedirect();

        $user = $user->fresh();
        $this->assertFalse($user->can('ventes.vendre'));
        $this->assertTrue($user->can('rapports.voir'));
    }

    public function test_la_page_des_droits_affiche_les_libelles(): void
    {
        $user = User::factory()->vendeur($this->a)->create();

        $this->actingAs($this->patron)->get("/utilisateurs/{$user->id}/droits")
            ->assertOk()
            ->assertSee('Vendre et faire un troc')
            ->assertSee('Vérifier le comptage de la caisse');
    }

    public function test_un_droit_inconnu_est_refuse(): void
    {
        $user = User::factory()->vendeur($this->a)->create();

        $this->actingAs($this->patron)
            ->put("/utilisateurs/{$user->id}/droits", ['permissions' => ['droit.invente']])
            ->assertSessionHasErrors('permissions.0');
    }

    public function test_un_changement_de_droits_est_journalise_avant_apres(): void
    {
        $user = User::factory()->vendeur($this->a)->create();

        $this->actingAs($this->patron)
            ->put("/utilisateurs/{$user->id}/droits", ['permissions' => ['ventes.vendre']]);

        $log = Activity::where('log_name', 'droits')->firstOrFail();
        $this->assertContains('caisse.compter_cloturer', $log->properties['old']);
        $this->assertSame(['ventes.vendre'], $log->properties['attributes']);
        $this->assertSame($user->id, $log->subject_id);
    }

    public function test_desactiver_puis_reactiver_un_compte(): void
    {
        $user = User::factory()->vendeur($this->a)->create();
        $this->actingAs($this->patron);

        $this->patch("/utilisateurs/{$user->id}/activation")->assertRedirect();
        $this->assertFalse($user->fresh()->is_active);
        $this->patch("/utilisateurs/{$user->id}/activation")->assertRedirect();
        $this->assertTrue($user->fresh()->is_active);

        $this->delete("/utilisateurs/{$user->id}")->assertStatus(405);
    }

    public function test_le_patron_ne_peut_pas_se_desactiver_lui_meme_ni_desactiver_le_dernier_patron_actif(): void
    {
        $this->actingAs($this->patron)
            ->patch("/utilisateurs/{$this->patron->id}/activation")
            ->assertSessionHasErrors('general');
        $this->assertTrue($this->patron->fresh()->is_active);

        $this->put("/utilisateurs/{$this->patron->id}", $this->payload([
            'phone' => $this->patron->phone, 'role' => 'vendeur', 'password' => '', 'password_confirmation' => '',
        ]))->assertSessionHasErrors('role');
        $this->assertTrue($this->patron->fresh()->isPatron());
    }

    public function test_un_gerant_et_un_vendeur_recoivent_403_sur_les_comptes(): void
    {
        foreach ([User::factory()->gerant($this->a)->create(), User::factory()->vendeur($this->a)->create()] as $user) {
            $this->actingAs($user)->get('/utilisateurs')->assertForbidden();
            $this->actingAs($user)->post('/utilisateurs', $this->payload())->assertForbidden();
            $this->actingAs($user)->put("/utilisateurs/{$user->id}/droits", ['permissions' => []])->assertForbidden();
        }
    }

    public function test_deux_vendeurs_de_deux_boutiques_ne_voient_que_leur_boutique(): void
    {
        // Scénario de fin d'étape : le patron crée deux boutiques et un vendeur dans chacune.
        $this->actingAs($this->patron);
        $this->post('/boutiques', ['name' => 'Nonké', 'city' => 'Abengourou', 'receipt_prefix' => 'ABG']);
        $this->post('/boutiques', ['name' => 'Nonké', 'city' => 'Agnibilékrou', 'receipt_prefix' => 'AGN']);
        $abg = Shop::where('receipt_prefix', 'ABG')->firstOrFail();
        $agn = Shop::where('receipt_prefix', 'AGN')->firstOrFail();
        $this->post('/utilisateurs', $this->payload(['phone' => '0711111111', 'shop_id' => $abg->id]));
        $this->post('/utilisateurs', $this->payload(['phone' => '0722222222', 'shop_id' => $agn->id]));
        $this->post('/deconnexion');

        $vendeurAbg = User::where('phone', '0711111111')->firstOrFail();
        $vendeurAgn = User::where('phone', '0722222222')->firstOrFail();

        $this->actingAs($vendeurAgn);
        activity('test')->log('Action à Agnibilékrou');

        $this->actingAs($vendeurAbg)->get('/')->assertSee('Nonké Abengourou')->assertDontSee('Agnibilékrou');
        $this->assertSame(0, Activity::where('log_name', 'test')->count());

        $this->actingAs($vendeurAgn)->get('/')->assertSee('Nonké Agnibilékrou')->assertDontSee('Abengourou');
        $this->assertSame(1, Activity::where('log_name', 'test')->count());
    }
}
