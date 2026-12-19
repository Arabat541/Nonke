<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreatePatronCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_cree_un_patron_sans_boutique_avec_le_role_patron(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->artisan('nonke:create-patron', [
            '--name' => 'Elysé Assandé',
            '--phone' => '+225 05 05 05 05 05',
            '--password' => 'motdepasse-solide',
        ])->assertSuccessful();

        $patron = User::where('phone', '0505050505')->firstOrFail();
        $this->assertNull($patron->shop_id);
        $this->assertTrue($patron->isPatron());
    }

    public function test_refuse_un_mot_de_passe_trop_court(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->artisan('nonke:create-patron', [
            '--name' => 'X', '--phone' => '0505050505', '--password' => 'court',
        ])->assertFailed();

        $this->assertSame(0, User::count());
    }
}
