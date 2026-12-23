<?php

namespace Tests\Feature;

use App\Enums\SupplierEntryType;
use App\Models\Activity;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use App\Support\ActivityPresenter;
use App\Support\Navigation;
use App\Support\Phone;
use App\Support\SupplierAccess;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupplierTest extends TestCase
{
    use RefreshDatabase;

    private Shop $a;

    private User $patron;

    private User $gerant;

    private User $vendeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->a = Shop::factory()->create();
        $this->patron = User::factory()->patron()->create();
        $this->gerant = User::factory()->gerant($this->a)->create();
        $this->vendeur = User::factory()->vendeur($this->a)->create();
    }

    /** @return array<string, mixed> */
    private function data(array $overrides = []): array
    {
        return $overrides + ['name' => 'Grossiste Adjamé', 'payment_terms_days' => 30, 'warranty_days' => 90];
    }

    public function test_gerer_cree_et_modifie_une_fiche(): void
    {
        $this->vendeur->givePermissionTo('fournisseurs.gerer');
        $this->actingAs($this->vendeur)->get('/fournisseurs/creer')->assertOk();

        $this->post('/fournisseurs', $this->data([
            'contact_name' => 'Awa', 'phone' => '+225 07 07 12 34 56', 'phone2' => '01 02 03 04 05',
            'city' => 'Abidjan', 'address' => 'Marché', 'note' => 'Livre le mardi',
        ]))->assertRedirect();

        $supplier = Supplier::firstOrFail();
        $this->assertSame('0707123456', $supplier->phone);
        $this->assertSame('0102030405', $supplier->phone2);
        $this->assertSame(30, $supplier->payment_terms_days);
        $this->assertSame(90, $supplier->warranty_days);

        $this->get("/fournisseurs/{$supplier->id}")->assertOk()
            ->assertSee('Livre le mardi')->assertSee('tel:0707123456', false)->assertSee('https://wa.me/2250707123456', false);
        $this->get("/fournisseurs/{$supplier->id}/modifier")->assertOk();
        $this->put("/fournisseurs/{$supplier->id}", $this->data(['city' => 'Bouaké', 'phone' => '0505050505']))
            ->assertRedirect("/fournisseurs/{$supplier->id}");
        $this->assertSame('Bouaké', $supplier->fresh()->city);
        $this->assertNull($supplier->fresh()->phone2);

        $log = Activity::withoutGlobalScopes()->where('log_name', 'fournisseur')->where('event', 'updated')->firstOrFail();
        $this->assertNull($log->shop_id);
        $this->assertSame('supplier', $log->subject_type);
        $this->assertSame('Fournisseurs', ActivityPresenter::logName('fournisseur'));
        $rows = collect(ActivityPresenter::changes('fournisseur', $log->properties->all()))->keyBy('label');
        $this->assertSame(Phone::format('0505050505'), $rows['Téléphone']['new']);
        $this->assertSame(Phone::format('0102030405'), $rows['Second téléphone']['old']);
    }

    public function test_les_delais_vides_valent_zero_et_un_numero_illisible_est_refuse(): void
    {
        $this->actingAs($this->patron)
            ->post('/fournisseurs', ['name' => 'Sans délai', 'payment_terms_days' => '', 'warranty_days' => ''])
            ->assertSessionHasNoErrors();
        $this->assertSame([0, 0], [Supplier::first()->payment_terms_days, Supplier::first()->warranty_days]);

        $this->post('/fournisseurs', $this->data(['phone' => 'inconnu']))->assertSessionHasErrors('phone');
        $this->assertSame(1, Supplier::count());
    }

    public function test_stock_acheter_cree_en_json_mais_ne_modifie_pas(): void
    {
        $this->vendeur->givePermissionTo('stock.acheter');

        $response = $this->actingAs($this->vendeur)->postJson('/fournisseurs', $this->data())->assertCreated();

        $supplier = Supplier::firstOrFail();
        $response->assertExactJson([
            'id' => $supplier->id, 'name' => 'Grossiste Adjamé', 'payment_terms_days' => 30, 'warranty_days' => 90,
        ]);
        $this->put("/fournisseurs/{$supplier->id}", $this->data(['city' => 'Autre']))->assertForbidden();
        $this->get("/fournisseurs/{$supplier->id}/modifier")->assertForbidden();
        $this->get('/fournisseurs/creer')->assertForbidden();
        $this->assertNull($supplier->fresh()->city);
    }

    public function test_sans_droit_pas_de_creation(): void
    {
        $this->actingAs($this->gerant)->postJson('/fournisseurs', $this->data())->assertForbidden();
        $this->assertSame(0, Supplier::count());
    }

    public function test_nom_deja_pris_malgre_accents_et_espaces(): void
    {
        Supplier::factory()->create(['name' => 'Grossiste Adjamé']);

        foreach (['grossiste  adjame', " GROSSISTE\u{00A0}ADJAMÉ "] as $name) {
            $this->actingAs($this->patron)
                ->post('/fournisseurs', $this->data(['name' => $name, 'confirm_similar' => 1]))
                ->assertSessionHasErrors(['name' => 'Ce fournisseur existe déjà : Grossiste Adjamé.']);
        }
        $this->assertSame(1, Supplier::count());
    }

    public function test_creation_simultanee_du_meme_nom_donne_un_message(): void
    {
        // Un autre enregistrement passe entre la validation et l'écriture.
        Supplier::creating(function (): void {
            DB::table('suppliers')->insert(['name' => 'Grossiste Adjamé']);
        });

        $this->actingAs($this->patron)->post('/fournisseurs', $this->data())
            ->assertSessionHasErrors(['name' => 'Ce fournisseur existe déjà : Grossiste Adjamé.']);
    }

    public function test_nom_proche_demande_confirmation(): void
    {
        $supplier = Supplier::factory()->create(['name' => 'Grossiste Adjamé']);

        $this->actingAs($this->patron)
            ->post('/fournisseurs', $this->data(['name' => 'Grossiste Adjamee']))
            ->assertSessionHasErrors('name');
        $this->assertSame(1, Supplier::count());

        $this->post('/fournisseurs', $this->data(['name' => 'Grossiste Adjamee', 'confirm_similar' => 1]))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, Supplier::count());

        // Enregistrer une fiche sans changer son nom ne redemande rien.
        $this->put("/fournisseurs/{$supplier->id}", $this->data())->assertSessionHasNoErrors();
    }

    public function test_delais_invalides_refuses(): void
    {
        $this->actingAs($this->patron);
        foreach (['payment_terms_days' => [-1, 1.5, 366, 400], 'warranty_days' => [-1, 1.5, 731, 1000]] as $field => $values) {
            foreach ($values as $value) {
                $this->post('/fournisseurs', $this->data([$field => $value]))->assertSessionHasErrors($field);
            }
        }
        $this->assertSame(0, Supplier::count());

        $this->post('/fournisseurs', $this->data(['payment_terms_days' => 365, 'warranty_days' => 730]))
            ->assertSessionHasNoErrors();
    }

    public function test_archivage_reserve_au_patron(): void
    {
        $supplier = Supplier::factory()->create();
        $this->gerant->givePermissionTo('fournisseurs.gerer');

        $this->actingAs($this->gerant)->patch("/fournisseurs/{$supplier->id}/archiver")->assertForbidden();
        $this->assertNull($supplier->fresh()->archived_at);

        $this->actingAs($this->patron)->patch("/fournisseurs/{$supplier->id}/archiver")->assertRedirect();
        $this->assertTrue($supplier->fresh()->isArchived());
        $this->assertSame(0, Supplier::active()->count());
    }

    public function test_archivage_refuse_avec_une_dette_ou_un_avoir(): void
    {
        $this->actingAs($this->patron);
        $b = Shop::factory()->create();
        $entry = fn (Supplier $supplier, Shop $shop, int $amount) => SupplierLedgerEntry::create([
            'shop_id' => $shop->id, 'supplier_id' => $supplier->id, 'type' => SupplierEntryType::Avoir,
            'amount' => $amount, 'document_type' => 'supplier', 'document_id' => $supplier->id,
        ]);
        $debt = Supplier::factory()->create();
        $entry($debt, $b, 50000);
        $credit = Supplier::factory()->create();
        $entry($credit, $b, -50000);
        // Le total du réseau vaut 0, mais chaque compte reste ouvert.
        $both = Supplier::factory()->create();
        $entry($both, $this->a, 50000);
        $entry($both, $b, -50000);

        foreach ([$debt, $credit, $both] as $supplier) {
            $this->patch("/fournisseurs/{$supplier->id}/archiver")->assertSessionHasErrors('general');
            $this->assertFalse($supplier->fresh()->isArchived());
        }

        $entry($debt, $b, -50000);
        $this->patch("/fournisseurs/{$debt->id}/archiver")->assertSessionHasNoErrors();
        $this->assertTrue($debt->fresh()->isArchived());
    }

    public function test_reactivation(): void
    {
        $supplier = Supplier::factory()->archived()->create();

        $this->actingAs($this->gerant)->patch("/fournisseurs/{$supplier->id}/reactiver")->assertForbidden();
        $this->actingAs($this->patron)->patch("/fournisseurs/{$supplier->id}/reactiver")->assertRedirect();

        $this->assertFalse($supplier->fresh()->isArchived());
    }

    public function test_acces_liste(): void
    {
        $supplier = Supplier::factory()->create(['name' => 'Grossiste Adjamé', 'phone' => '0707123456']);
        Supplier::factory()->create(['name' => 'Autre maison', 'phone' => '0102030405']);
        $menu = fn (User $user) => in_array('Fournisseurs', array_column(Navigation::for($user), 'label'), true);

        $this->actingAs($this->vendeur)->get('/fournisseurs')->assertForbidden();
        $this->get("/fournisseurs/{$supplier->id}")->assertForbidden();
        $this->assertFalse($menu($this->vendeur));

        $this->actingAs($this->gerant)->get('/fournisseurs')->assertOk()->assertSee('Autre maison');
        $this->assertTrue($menu($this->gerant));
        foreach (['adjame', '07 07 12'] as $q) {
            $this->get('/fournisseurs?q='.urlencode($q))->assertOk()
                ->assertSee('Grossiste Adjamé')->assertDontSee('Autre maison');
        }
    }

    public function test_qui_voit_les_fournisseurs_et_les_montants(): void
    {
        foreach (['stock.acheter', 'fournisseurs.gerer', 'fournisseurs.payer', 'fournisseurs.retourner', 'marges.voir'] as $permission) {
            $user = User::factory()->vendeur($this->a)->create();
            $user->givePermissionTo($permission);

            $this->assertTrue(SupplierAccess::seesSuppliers($user), $permission);
            $this->assertSame(in_array($permission, ['fournisseurs.payer', 'marges.voir'], true), SupplierAccess::seesAmounts($user), $permission);
        }
        $this->assertFalse(SupplierAccess::seesSuppliers($this->vendeur));
        $this->assertFalse(SupplierAccess::seesAmounts($this->vendeur));
    }

    public function test_migration_des_droits(): void
    {
        $gerant = User::factory()->gerant($this->a)->create();
        $gerant->syncPermissions(['stock.acheter']);
        $acheteur = User::factory()->vendeur($this->a)->create();
        $acheteur->givePermissionTo('stock.acheter');

        (require database_path('migrations/2026_12_23_060001_grant_supplier_permissions.php'))->up();

        $supplierRights = fn (User $user) => $user->fresh()->getPermissionNames()
            ->filter(fn (string $name) => str_starts_with($name, 'fournisseurs.'))->sort()->values()->all();
        $this->assertSame(['fournisseurs.payer', 'fournisseurs.retourner'], $supplierRights($gerant));
        $this->assertSame(['fournisseurs.payer'], $supplierRights($acheteur));
        $this->assertSame([], $supplierRights($this->vendeur));
    }

    /** Un champ envoyé en tableau est refusé par la validation, et le formulaire se réaffiche. */
    public function test_champs_en_tableau_refuses(): void
    {
        $supplier = Supplier::factory()->create(['name' => 'Zed Mobile']);
        $fields = ['name', 'contact_name', 'phone', 'phone2', 'city', 'address', 'note', 'payment_terms_days', 'warranty_days'];
        $bad = array_fill_keys($fields, ['x']) + ['confirm_similar' => ['1']];
        $this->actingAs($this->patron);

        $this->from('/fournisseurs/creer')->post('/fournisseurs', $bad)->assertRedirect('/fournisseurs/creer')->assertSessionHasErrors($fields);
        $this->get('/fournisseurs/creer')->assertOk();
        $edit = route('fournisseurs.edit', $supplier);
        $this->from($edit)->put(route('fournisseurs.update', $supplier), $bad)->assertRedirect($edit)->assertSessionHasErrors($fields);
        $this->get($edit)->assertOk();
        $this->postJson('/fournisseurs', $bad)->assertUnprocessable()->assertJsonValidationErrors($fields);
        $this->assertSame(['Zed Mobile'], Supplier::pluck('name')->all());
    }

    public function test_recherche_en_tableau_ignoree(): void
    {
        Supplier::factory()->create(['name' => 'Zed Mobile']);

        $this->actingAs($this->patron)->get('/fournisseurs?q[]=abc')->assertOk()->assertSee('Zed Mobile');
    }
}
