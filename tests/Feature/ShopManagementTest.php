<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ShopManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->patron = User::factory()->patron()->create();
    }

    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Nonké',
            'city' => 'Abengourou',
            'address' => 'Quartier Commerce',
            'phone_1' => '+225 07 11 22 33 44',
            'phone_2' => '',
            'receipt_prefix' => 'abg',
            'thermal_printer' => 'Ticket 58 mm comptoir',
            'a5_printer' => 'HP Laser 400',
            ...$overrides,
        ];
    }

    public function test_le_patron_cree_une_boutique(): void
    {
        $this->actingAs($this->patron)
            ->post('/boutiques', $this->payload())
            ->assertRedirect('/boutiques');

        $shop = Shop::firstOrFail();
        $this->assertSame('Nonké Abengourou', $shop->displayName());
        $this->assertSame('0711223344', $shop->phone_1);
        $this->assertNull($shop->phone_2);
        $this->assertTrue(Activity::where('log_name', 'boutiques')->where('event', 'created')->exists());
    }

    public function test_le_prefixe_de_recu_est_unique_et_mis_en_majuscules(): void
    {
        $this->actingAs($this->patron)->post('/boutiques', $this->payload());
        $this->assertSame('ABG', Shop::first()->receipt_prefix);

        $this->post('/boutiques', $this->payload(['city' => 'Autre', 'receipt_prefix' => 'ABG']))
            ->assertSessionHasErrors('receipt_prefix');
        $this->post('/boutiques', $this->payload(['city' => 'Autre', 'receipt_prefix' => 'A-1']))
            ->assertSessionHasErrors('receipt_prefix');
        $this->assertSame(1, Shop::count());
    }

    public function test_le_patron_modifie_une_boutique_et_garde_son_prefixe(): void
    {
        $shop = Shop::factory()->create(['receipt_prefix' => 'ABG']);

        $this->actingAs($this->patron)
            ->put("/boutiques/{$shop->id}", $this->payload(['address' => 'Nouvelle adresse', 'receipt_prefix' => 'ABG']))
            ->assertRedirect('/boutiques');

        $this->assertSame('Nouvelle adresse', $shop->fresh()->address);
    }

    public function test_le_logo_est_enregistre_sur_le_disque_public(): void
    {
        Storage::fake('public');

        $this->actingAs($this->patron)->post('/boutiques', $this->payload([
            'logo' => UploadedFile::fake()->image('logo.png', 200, 200),
        ]));

        $shop = Shop::firstOrFail();
        $this->assertNotNull($shop->logo_path);
        Storage::disk('public')->assertExists($shop->logo_path);
    }

    public function test_archiver_puis_reactiver_une_boutique(): void
    {
        $shop = Shop::factory()->create();
        $this->actingAs($this->patron);

        $this->patch("/boutiques/{$shop->id}/archiver")->assertRedirect();
        $this->assertFalse($shop->fresh()->is_active);

        $this->patch("/boutiques/{$shop->id}/reactiver")->assertRedirect();
        $this->assertTrue($shop->fresh()->is_active);

        $this->delete("/boutiques/{$shop->id}")->assertStatus(405);
    }

    public function test_un_gerant_et_un_vendeur_recoivent_403_sur_les_boutiques(): void
    {
        $shop = Shop::factory()->create();

        foreach ([User::factory()->gerant($shop)->create(), User::factory()->vendeur($shop)->create()] as $user) {
            $this->actingAs($user)->get('/boutiques')->assertForbidden();
            $this->actingAs($user)->post('/boutiques', $this->payload())->assertForbidden();
            $this->actingAs($user)->patch("/boutiques/{$shop->id}/archiver")->assertForbidden();
        }
    }

    public function test_le_formulaire_de_creation_propose_le_nom_nonke(): void
    {
        $this->actingAs($this->patron)
            ->get('/boutiques/creer')
            ->assertOk()
            ->assertSee('value="Nonké"', false);
    }

    public function test_la_liste_montre_les_boutiques_archivees_a_part(): void
    {
        Shop::factory()->create(['city' => 'Abengourou']);
        Shop::factory()->archived()->create(['city' => 'Korhogo']);

        $this->actingAs($this->patron)->get('/boutiques')
            ->assertOk()
            ->assertSeeInOrder(['Abengourou', 'Archivées', 'Korhogo']);
    }
}
