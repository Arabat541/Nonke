<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Shop;
use App\Models\User;
use App\Support\ShopContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityLogScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;

    private Shop $a;

    private Shop $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->patron = User::factory()->patron()->create(['name' => 'Le Patron']);
        $this->a = Shop::factory()->create();
        $this->b = Shop::factory()->create();
    }

    private function logAs(User $user, string $description, string $date): void
    {
        $this->actingAs($user);
        activity('test')->log($description);
        Activity::latest('id')->first()->forceFill(['created_at' => $date])->saveQuietly();
    }

    public function test_le_patron_voit_le_journal_pagine_et_filtre_par_date(): void
    {
        $this->logAs(User::factory()->vendeur($this->a)->create(), 'Action du 10 décembre', '2026-12-10 09:00:00');
        $this->logAs(User::factory()->vendeur($this->a)->create(), 'Action du 15 décembre', '2026-12-15 09:00:00');

        $this->actingAs($this->patron)->get('/journal')
            ->assertOk()->assertSee('Action du 10 décembre')->assertSee('Action du 15 décembre');

        $this->get('/journal?du=2026-12-12&au=2026-12-31')
            ->assertOk()->assertSee('Action du 15 décembre')->assertDontSee('Action du 10 décembre');
    }

    public function test_le_journal_est_pagine_par_25(): void
    {
        $vendeur = User::factory()->vendeur($this->a)->create();
        $this->actingAs($vendeur);
        for ($i = 1; $i <= 30; $i++) {
            activity('test')->log("Ligne $i");
        }

        $this->actingAs($this->patron)->get('/journal')
            ->assertOk()->assertSee('Ligne 30')->assertDontSee('Ligne 5<', false);
        $this->get('/journal?page=2')->assertOk()->assertSee('Ligne 5');
    }

    public function test_le_filtre_boutique_suit_le_selecteur(): void
    {
        $this->logAs(User::factory()->vendeur($this->a)->create(), 'Action dans A', '2026-12-15 09:00:00');
        $this->logAs(User::factory()->vendeur($this->b)->create(), 'Action dans B', '2026-12-15 10:00:00');

        $this->actingAs($this->patron);
        app(ShopContext::class)->select($this->a->id);

        $this->get('/journal')->assertOk()->assertSee('Action dans A')->assertDontSee('Action dans B');
    }

    public function test_le_journal_affiche_les_changements_avant_apres(): void
    {
        $this->actingAs($this->patron);
        $this->a->update(['address' => 'Nouvelle adresse du marché']);

        $this->get('/journal')->assertOk()
            ->assertSee('Adresse')
            ->assertSee('Quartier Commerce')
            ->assertSee('Nouvelle adresse du marché');
    }

    public function test_un_gerant_et_un_vendeur_recoivent_403(): void
    {
        foreach ([User::factory()->gerant($this->a)->create(), User::factory()->vendeur($this->a)->create()] as $user) {
            $this->actingAs($user)->get('/journal')->assertForbidden();
        }
    }
}
