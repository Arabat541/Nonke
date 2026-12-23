<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Shop;
use App\Models\User;
use App\Support\Settings;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, SettingsSeeder::class]);
        $this->patron = User::factory()->patron()->create();
    }

    private function valid(array $overrides = []): array
    {
        return [
            'remise_plafond_pct' => 5,
            'credit_acompte_min_pct' => 40,
            'credit_duree_max_mois' => 3,
            'penalite_type' => 'pourcentage',
            'penalite_valeur' => 1,
            'penalite_rythme' => 'mois',
            'penalite_grace_jours' => 2,
            'penalite_plafond' => '',
            'credit_retractation_jours' => 3,
            'credit_defaut_jours' => 15,
            'credit_mise_en_demeure_jours' => 7,
            'credit_restitution_jours' => 7,
            'credit_conservation_ans' => 5,
            'credit_contact_donnees' => '',
            'credit_artci_numero' => '',
            'transfert_alerte_heures' => 24,
            'retour_fournisseur_alerte_jours' => 14,
            ...$overrides,
        ];
    }

    public function test_le_seeder_pose_les_valeurs_de_depart(): void
    {
        $settings = app(Settings::class);

        $this->assertSame(5, $settings->get('remise_plafond_pct'));
        $this->assertSame(40, $settings->get('credit_acompte_min_pct'));
        $this->assertSame(3, $settings->get('credit_duree_max_mois'));
        $this->assertSame('pourcentage', $settings->get('penalite_type'));
        $this->assertSame(1, $settings->get('penalite_valeur'));
        $this->assertSame('mois', $settings->get('penalite_rythme'));
        $this->assertSame(2, $settings->get('penalite_grace_jours'));
        $this->assertNull($settings->get('penalite_plafond'));
        $this->assertSame(24, $settings->get('transfert_alerte_heures'));
    }

    public function test_le_seeder_n_ecrase_pas_une_valeur_existante(): void
    {
        app(Settings::class)->set('remise_plafond_pct', 8);

        $this->seed(SettingsSeeder::class);

        $this->assertSame(8, app(Settings::class)->get('remise_plafond_pct'));
    }

    public function test_le_patron_modifie_le_plafond_de_remise_et_c_est_journalise(): void
    {
        $this->actingAs($this->patron)
            ->put('/reglages', $this->valid(['remise_plafond_pct' => 7]))
            ->assertRedirect('/reglages');

        $this->assertSame(7, app(Settings::class)->get('remise_plafond_pct'));
        $log = Activity::where('log_name', 'reglages')->firstOrFail();
        $this->assertSame(5, $log->properties['old']['remise_plafond_pct']);
        $this->assertSame(7, $log->properties['attributes']['remise_plafond_pct']);
        $this->assertSame(1, Activity::where('log_name', 'reglages')->count(), 'Seuls les réglages modifiés sont journalisés, en une ligne.');
    }

    public function test_un_pourcentage_hors_bornes_est_refuse(): void
    {
        $this->actingAs($this->patron);

        $this->put('/reglages', $this->valid(['remise_plafond_pct' => 101]))->assertSessionHasErrors('remise_plafond_pct');
        $this->put('/reglages', $this->valid(['credit_acompte_min_pct' => -1]))->assertSessionHasErrors('credit_acompte_min_pct');
        $this->put('/reglages', $this->valid(['penalite_type' => 'autre']))->assertSessionHasErrors('penalite_type');
        $this->assertSame(5, app(Settings::class)->get('remise_plafond_pct'));
    }

    public function test_un_plafond_de_penalite_vide_reste_vide_et_un_montant_est_garde(): void
    {
        $this->actingAs($this->patron)->put('/reglages', $this->valid(['penalite_plafond' => '5000']));
        $this->assertSame(5000, app(Settings::class)->get('penalite_plafond'));

        $this->put('/reglages', $this->valid(['penalite_plafond' => '']));
        $this->assertNull(app(Settings::class)->get('penalite_plafond'));
    }

    public function test_un_vendeur_recoit_403(): void
    {
        $vendeur = User::factory()->vendeur(Shop::factory()->create())->create();

        $this->actingAs($vendeur)->get('/reglages')->assertForbidden();
        $this->actingAs($vendeur)->put('/reglages', $this->valid())->assertForbidden();
    }

    public function test_un_gerant_a_qui_le_patron_ouvre_parametres_gerer_y_accede(): void
    {
        $gerant = User::factory()->gerant(Shop::factory()->create())->create();
        $this->actingAs($gerant)->get('/reglages')->assertForbidden();

        $gerant->givePermissionTo('parametres.gerer');

        $this->actingAs($gerant->fresh())->get('/reglages')->assertOk()->assertSee('Plafond de remise');
    }

    public function test_les_reglages_sont_communs_a_toutes_les_boutiques(): void
    {
        app(Settings::class)->set('remise_plafond_pct', 6);

        $this->actingAs(User::factory()->vendeur(Shop::factory()->create())->create());
        $this->assertSame(6, app(Settings::class)->get('remise_plafond_pct'));

        $this->actingAs(User::factory()->vendeur(Shop::factory()->create())->create());
        $this->assertSame(6, app(Settings::class)->get('remise_plafond_pct'));
    }
}
