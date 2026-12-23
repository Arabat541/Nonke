<?php

namespace Tests\Feature;

use App\Actions\CreateUser;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolesAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_le_seeder_cree_les_3_roles_et_les_26_droits(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class); // deuxième passage : aucun doublon

        $this->assertSame(['gerant', 'patron', 'vendeur'], Role::orderBy('name')->pluck('name')->all());
        $this->assertSame(26, Permission::count());
    }

    public function test_un_vendeur_recoit_les_droits_par_defaut_du_vendeur(): void
    {
        $vendeur = User::factory()->vendeur(Shop::factory()->create())->create();

        $this->assertTrue($vendeur->can('ventes.vendre'));
        $this->assertTrue($vendeur->can('caisse.compter_cloturer'));
        $this->assertTrue($vendeur->can('credits.creer'));
        $this->assertFalse($vendeur->can('marges.voir'));
        $this->assertFalse($vendeur->can('caisse.verifier'));
        $this->assertFalse($vendeur->can('prix.fixer_neuf'));
    }

    public function test_un_gerant_ne_peut_pas_compter_la_caisse_mais_peut_la_verifier(): void
    {
        $gerant = User::factory()->gerant(Shop::factory()->create())->create();

        $this->assertFalse($gerant->can('caisse.compter_cloturer'));
        $this->assertTrue($gerant->can('caisse.verifier'));
        $this->assertTrue($gerant->can('prix.fixer_occasion'));
        $this->assertFalse($gerant->can('prix.fixer_neuf'));
    }

    public function test_retirer_un_droit_a_un_seul_vendeur_ne_touche_pas_les_autres(): void
    {
        $shop = Shop::factory()->create();
        $a = User::factory()->vendeur($shop)->create();
        $b = User::factory()->vendeur($shop)->create();

        $a->revokePermissionTo('ventes.vendre');

        $this->assertFalse($a->fresh()->can('ventes.vendre'));
        $this->assertTrue($b->fresh()->can('ventes.vendre'));
    }

    public function test_le_patron_a_tous_les_droits_meme_sans_case(): void
    {
        $patron = User::factory()->patron()->create();
        $patron->syncPermissions([]);

        foreach (array_keys(config('nonke_permissions.labels')) as $droit) {
            $this->assertTrue($patron->fresh()->can($droit), $droit);
        }
    }

    public function test_le_telephone_est_normalise_a_la_creation(): void
    {
        $user = app(CreateUser::class)->handle([
            'name' => 'Awa Koné',
            'phone' => '+225 07 07 07 07 07',
            'password' => 'motdepasse',
            'role' => 'vendeur',
            'shop_id' => Shop::factory()->create()->id,
        ]);

        $this->assertSame('0707070707', $user->fresh()->phone);
        $this->assertTrue($user->hasRole('vendeur'));
    }
}
