<?php

namespace Tests\Feature;

use App\Actions\CreateUser;
use App\Models\Activity;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private Shop $a;

    private Shop $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->a = Shop::factory()->create();
        $this->b = Shop::factory()->create();
    }

    public function test_une_modification_de_boutique_est_journalisee_avec_avant_apres(): void
    {
        $this->actingAs(User::factory()->patron()->create());
        $ancien = $this->a->city;

        $this->a->update(['city' => 'Ville hors liste']);

        $log = Activity::where('log_name', 'boutiques')->where('event', 'updated')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($ancien, $log->properties['old']['city']);
        $this->assertSame('Ville hors liste', $log->properties['attributes']['city']);
    }

    public function test_une_action_dun_vendeur_porte_sa_boutique(): void
    {
        $this->actingAs(User::factory()->vendeur($this->a)->create());

        activity('test')->log('Action du vendeur');

        $this->assertSame($this->a->id, Activity::where('log_name', 'test')->first()->shop_id);
    }

    public function test_un_vendeur_de_a_ne_lit_pas_le_journal_de_b(): void
    {
        $this->actingAs(User::factory()->vendeur($this->b)->create());
        activity('test')->log('Action dans B');

        $this->actingAs(User::factory()->vendeur($this->a)->create());

        $this->assertSame(0, Activity::where('log_name', 'test')->count());
    }

    public function test_une_action_du_patron_en_vue_toutes_a_un_shop_id_nul_et_reste_invisible_aux_vendeurs(): void
    {
        $this->actingAs(User::factory()->patron()->create());
        activity('test')->log('Action du patron');
        $this->assertNull(Activity::where('log_name', 'test')->first()->shop_id);

        $this->actingAs(User::factory()->vendeur($this->a)->create());
        $this->assertSame(0, Activity::where('log_name', 'test')->count());
    }

    public function test_le_mot_de_passe_n_apparait_jamais_dans_le_journal(): void
    {
        $this->actingAs(User::factory()->patron()->create());
        $user = app(CreateUser::class)->handle([
            'name' => 'Koffi', 'phone' => '0101010101', 'password' => 'secret-123',
            'role' => 'vendeur', 'shop_id' => $this->a->id,
        ]);
        $user->update(['password' => 'nouveau-secret', 'name' => 'Koffi Yao']);

        $logs = Activity::where('log_name', 'comptes')->get();
        $this->assertGreaterThanOrEqual(2, $logs->count());
        foreach ($logs as $log) {
            $this->assertStringNotContainsString('password', json_encode($log->properties));
            $this->assertStringNotContainsString('secret', json_encode($log->properties));
        }
    }
}
