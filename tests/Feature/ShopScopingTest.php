<?php

namespace Tests\Feature;

use App\Exceptions\MissingShopContext;
use App\Models\Shop;
use App\Models\User;
use App\Support\ShopContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\ScopedThing;
use Tests\TestCase;

class ShopScopingTest extends TestCase
{
    use RefreshDatabase;

    private Shop $a;

    private Shop $b;

    private ScopedThing $thingA;

    private ScopedThing $thingB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        ScopedThing::createTable();

        $this->a = Shop::factory()->create();
        $this->b = Shop::factory()->create();
        $this->thingA = ScopedThing::create(['shop_id' => $this->a->id, 'label' => 'A']);
        $this->thingB = ScopedThing::create(['shop_id' => $this->b->id, 'label' => 'B']);
    }

    private function context(): ShopContext
    {
        return app(ShopContext::class);
    }

    public function test_un_vendeur_de_A_ne_lit_aucune_ligne_de_B(): void
    {
        $this->actingAs(User::factory()->vendeur($this->a)->create());

        $this->assertSame(['A'], ScopedThing::pluck('label')->all());
        $this->assertNull(ScopedThing::find($this->thingB->id));
    }

    public function test_le_patron_voit_tout_en_vue_toutes(): void
    {
        $this->actingAs(User::factory()->patron()->create());

        $this->assertTrue($this->context()->isAllShops());
        $this->assertSame(2, ScopedThing::count());
    }

    public function test_le_patron_ne_voit_que_la_boutique_choisie(): void
    {
        $this->actingAs(User::factory()->patron()->create());
        $this->context()->select($this->a->id);

        $this->assertSame(['A'], ScopedThing::pluck('label')->all());
        $this->assertSame($this->a->id, $this->context()->shop()->id);
    }

    public function test_un_vendeur_ne_peut_pas_choisir_une_autre_boutique(): void
    {
        $this->actingAs(User::factory()->vendeur($this->a)->create());

        $this->expectException(AuthorizationException::class);
        $this->context()->select($this->b->id);
    }

    public function test_un_vendeur_qui_poste_le_shop_id_de_B_enregistre_dans_A(): void
    {
        $this->actingAs(User::factory()->vendeur($this->a)->create());

        $thing = ScopedThing::create(['shop_id' => $this->b->id, 'label' => 'tentative']);

        $this->assertSame($this->a->id, $thing->fresh()->shop_id);
    }

    public function test_un_vendeur_ne_peut_pas_deplacer_une_ligne_vers_B(): void
    {
        $this->actingAs(User::factory()->vendeur($this->a)->create());

        $this->thingA->update(['shop_id' => $this->b->id]);

        $this->assertSame($this->a->id, $this->thingA->fresh()->shop_id);
    }

    public function test_le_patron_en_vue_toutes_ne_peut_pas_creer_sans_boutique(): void
    {
        $this->actingAs(User::factory()->patron()->create());

        $this->expectException(MissingShopContext::class);
        ScopedThing::create(['label' => 'sans boutique']);
    }

    public function test_une_boutique_choisie_puis_archivee_fait_retomber_sur_toutes(): void
    {
        $this->actingAs(User::factory()->patron()->create());
        $this->context()->select($this->a->id);

        $this->a->update(['is_active' => false]);

        $this->assertTrue($this->context()->isAllShops());
        $this->assertNull(session('selected_shop_id'));
        $this->assertSame(2, ScopedThing::count());
    }

    public function test_le_patron_ne_peut_pas_choisir_une_boutique_archivee(): void
    {
        $this->actingAs(User::factory()->patron()->create());
        $this->a->update(['is_active' => false]);

        $this->expectException(AuthorizationException::class);
        $this->context()->select($this->a->id);
    }
}
