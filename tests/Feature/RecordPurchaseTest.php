<?php

namespace Tests\Feature;

use App\Actions\Stock\RecordPurchase;
use App\Actions\Stock\SuggestedPrice;
use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RecordPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shopA;

    private Shop $shopB;

    private User $patron;

    private User $gerantA;

    private User $gerantB;

    private PhoneModel $a15;

    private Accessory $chargeur;

    private Supplier $grossiste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->shopA = Shop::factory()->create(['city' => 'Ville A']);
        $this->shopB = Shop::factory()->create(['city' => 'Ville B']);
        $this->patron = User::factory()->patron()->create();
        $this->gerantA = User::factory()->gerant($this->shopA)->create();
        $this->gerantB = User::factory()->gerant($this->shopB)->create();
        $this->gerantA->givePermissionTo('stock.acheter');
        $this->gerantB->givePermissionTo('stock.acheter');
        $this->a15 = PhoneModel::factory()->create(['brand' => 'Samsung', 'name' => 'Galaxy A15']);
        $this->chargeur = Accessory::factory()->create(['name' => 'Chargeur 25 W']);
        $this->grossiste = Supplier::factory()->create(['name' => 'Grossiste Adjamé']);
    }

    private function record(User $actor, array $devices = [], array $accessories = [], array $overrides = []): Purchase
    {
        $this->actingAs($actor);

        return app(RecordPurchase::class)->handle($actor, [
            'shop_id' => $actor->shop_id ?? $this->shopA->id,
            'supplier_id' => $this->grossiste->id,
            'invoice_number' => 'F-001',
            'purchased_on' => '2026-12-19',
            'idempotency_key' => (string) Str::uuid(),
            'devices' => $devices,
            'accessories' => $accessories,
            ...$overrides,
        ]);
    }

    private function device(array $overrides = []): array
    {
        return [
            'phone_model_id' => $this->a15->id,
            'imei' => '490154203237518',
            'condition' => 'occasion',
            'acquisition_cost' => 95000,
            'sale_price' => null,
            ...$overrides,
        ];
    }

    private function chargeurs(int $quantity, int $unitCost, ?int $salePrice = null): array
    {
        return ['accessory_id' => $this->chargeur->id, 'quantity' => $quantity, 'unit_cost' => $unitCost, 'sale_price' => $salePrice];
    }

    private function assertViolation(string $field, string $message, callable $call): void
    {
        try {
            $call();
            $this->fail('Une StockRuleViolation était attendue.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors);
            $this->assertSame($message, $e->errors[$field]);
        }
    }

    public function test_un_arrivage_cree_appareils_accessoires_et_mouvements(): void
    {
        $purchase = $this->record($this->gerantA, [$this->device()], [$this->chargeurs(10, 1500)]);

        $device = Device::firstOrFail();
        $this->assertSame($this->shopA->id, $device->shop_id);
        $this->assertSame(DeviceStatus::EnStock, $device->status);
        $this->assertSame(95000, $device->acquisition_cost);
        $this->assertSame(10, Product::firstOrFail()->quantity);
        $this->assertSame(2, StockMovement::count());
        $this->assertSame(2, $purchase->movements()->count());
        $this->assertSame($this->gerantA->id, $purchase->user_id);
    }

    public function test_cout_moyen_pondere(): void
    {
        $this->record($this->gerantA, [], [$this->chargeurs(10, 1500)]);
        $this->record($this->gerantA, [], [$this->chargeurs(10, 1800)]);

        $product = Product::firstOrFail();
        $this->assertSame(20, $product->quantity);
        $this->assertSame(1650, $product->average_cost);
    }

    public function test_cout_moyen_arrondi_au_franc(): void
    {
        $this->record($this->gerantA, [], [$this->chargeurs(1, 1000)]);
        $this->record($this->gerantA, [], [$this->chargeurs(2, 1001)]);

        $this->assertSame(1001, Product::firstOrFail()->average_cost); // 3002 / 3 = 1000,67
    }

    public function test_quantite_egale_somme_des_mouvements(): void
    {
        $this->record($this->gerantA, [], [$this->chargeurs(7, 1500)]);
        $this->record($this->gerantA, [], [$this->chargeurs(5, 1600)]);

        $product = Product::firstOrFail();
        $this->assertSame((int) $product->movements()->sum('quantity'), $product->quantity);
    }

    public function test_imei_mal_forme_refuse(): void
    {
        $this->assertViolation('devices.0.imei', "L'IMEI doit compter 15 chiffres.",
            fn () => $this->record($this->gerantA, [$this->device(['imei' => '49015420323751'])]));
        $this->assertSame(0, Device::count());
    }

    public function test_imei_avec_espaces_accepte(): void
    {
        $this->record($this->gerantA, [$this->device(['imei' => '49 0154 2032 37518'])]);

        $this->assertSame('490154203237518', Device::firstOrFail()->imei);
    }

    public function test_imei_en_double_dans_l_arrivage_refuse(): void
    {
        $this->assertViolation('devices.1.imei', 'Cet IMEI est saisi deux fois.',
            fn () => $this->record($this->gerantA, [$this->device(), $this->device()]));
        $this->assertSame(0, Device::count());
    }

    public function test_imei_en_stock_dans_une_autre_boutique_est_refuse(): void
    {
        $this->record($this->gerantA, [$this->device()]);

        $this->assertViolation('devices.0.imei', 'Cet IMEI est déjà en stock.',
            fn () => $this->record($this->gerantB, [$this->device()]));

        $this->assertSame(1, Device::withoutGlobalScopes()->count());
        $this->assertSame(1, Purchase::withoutGlobalScopes()->count());
    }

    public function test_le_patron_voit_dans_quelle_boutique_est_l_imei(): void
    {
        $this->record($this->gerantA, [$this->device()]);

        $this->assertViolation('devices.0.imei', "Cet IMEI est déjà en stock à {$this->shopA->displayName()}.",
            fn () => $this->record($this->patron, [$this->device()], [], ['shop_id' => $this->shopB->id]));
    }

    public function test_imei_vendu_rouvre_la_fiche(): void
    {
        $sold = Device::factory()->for($this->shopA)->sold()->create([
            'imei' => '490154203237518', 'sale_price' => 130000, 'acquisition_cost' => 90000, 'repair_cost' => 5000,
        ]);

        $this->record($this->gerantB, [$this->device(['acquisition_cost' => 70000])]);

        $device = Device::withoutGlobalScopes()->findOrFail($sold->id);
        $this->assertSame(1, Device::withoutGlobalScopes()->count());
        $this->assertSame($this->shopB->id, $device->shop_id);
        $this->assertSame(DeviceStatus::EnStock, $device->status);
        $this->assertSame(70000, $device->acquisition_cost);
        $this->assertSame(0, $device->repair_cost);
        $this->assertNull($device->sale_price);
    }

    public function test_cle_de_luhn_fausse_ne_bloque_pas(): void
    {
        $purchase = $this->record($this->gerantA, [$this->device(['imei' => '490154203237519'])]);

        $this->assertSame(1, Device::count());
        $this->assertSame(['490154203237519'], app(RecordPurchase::class)->luhnWarnings($purchase));
    }

    public function test_prix_neuf_ignore_si_pas_patron(): void
    {
        $this->record($this->gerantA, [$this->device(['condition' => 'neuf', 'sale_price' => 150000])]);

        $this->assertNull(Device::firstOrFail()->sale_price);
    }

    public function test_prix_neuf_garde_pour_le_patron(): void
    {
        $this->record($this->patron, [$this->device(['condition' => 'neuf', 'sale_price' => 150000])]);

        $device = Device::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(150000, $device->sale_price);
        $this->assertSame(DeviceCondition::Neuf, $device->condition);
    }

    public function test_prix_occasion_garde_pour_le_gerant(): void
    {
        $this->record($this->gerantA, [$this->device(['sale_price' => 120000])], [$this->chargeurs(10, 1500, 3000)]);

        $this->assertSame(120000, Device::firstOrFail()->sale_price);
        $this->assertSame(3000, Product::firstOrFail()->sale_price);
    }

    public function test_prix_ignore_pour_un_acheteur_sans_droit_prix(): void
    {
        $vendeur = User::factory()->vendeur($this->shopA)->create();
        $vendeur->givePermissionTo('stock.acheter');

        $this->record($vendeur, [$this->device(['sale_price' => 120000])], [$this->chargeurs(10, 1500, 3000)]);

        $this->assertNull(Device::firstOrFail()->sale_price);
        $this->assertNull(Product::firstOrFail()->sale_price);
    }

    public function test_le_prix_d_un_accessoire_deja_fixe_n_est_pas_ecrase(): void
    {
        $this->record($this->gerantA, [], [$this->chargeurs(10, 1500, 3000)]);
        $this->record($this->gerantA, [], [$this->chargeurs(10, 1800, 2500)]);

        $this->assertSame(3000, Product::firstOrFail()->sale_price);
    }

    public function test_arrivage_atomique(): void
    {
        $this->assertViolation('devices.1.imei', "L'IMEI doit compter 15 chiffres.",
            fn () => $this->record($this->gerantA, [$this->device(), $this->device(['imei' => '123'])], [$this->chargeurs(10, 1500)]));

        $this->assertSame(0, Device::count());
        $this->assertSame(0, Product::count());
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(0, Purchase::count());
    }

    public function test_meme_jeton_ne_cree_rien_en_double(): void
    {
        $key = (string) Str::uuid();
        $first = $this->record($this->gerantA, [], [$this->chargeurs(10, 1500)], ['idempotency_key' => $key]);
        $second = $this->record($this->gerantA, [], [$this->chargeurs(10, 1500)], ['idempotency_key' => $key]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Purchase::count());
        $this->assertSame(10, Product::firstOrFail()->quantity);
    }

    public function test_un_gerant_ecrit_toujours_dans_sa_boutique(): void
    {
        $this->record($this->gerantA, [$this->device()], [$this->chargeurs(1, 1500)], ['shop_id' => $this->shopB->id]);

        $this->assertSame($this->shopA->id, Purchase::firstOrFail()->shop_id);
        $this->assertSame($this->shopA->id, Device::firstOrFail()->shop_id);
        $this->assertSame($this->shopA->id, Product::firstOrFail()->shop_id);
    }

    public function test_prix_propose_dernier_du_meme_modele_et_etat_dans_la_boutique(): void
    {
        $this->record($this->gerantA, [$this->device(['imei' => '111111111111111', 'sale_price' => 80000])]);
        $this->travel(1)->minute();
        $this->record($this->gerantA, [$this->device(['imei' => '222222222222222', 'sale_price' => 85000])]);
        $this->record($this->patron, [$this->device(['imei' => '333333333333333', 'condition' => 'neuf', 'sale_price' => 120000])], [], ['shop_id' => $this->shopA->id]);
        $this->record($this->gerantB, [$this->device(['imei' => '444444444444444', 'sale_price' => 70000])]);

        $suggest = app(SuggestedPrice::class);
        $this->assertSame(85000, $suggest->for($this->shopA->id, $this->a15->id, DeviceCondition::Occasion));
        $this->assertSame(120000, $suggest->for($this->shopA->id, $this->a15->id, DeviceCondition::Neuf));
        $this->assertSame(70000, $suggest->for($this->shopB->id, $this->a15->id, DeviceCondition::Occasion));
        $other = PhoneModel::factory()->create();
        $this->assertNull($suggest->for($this->shopA->id, $other->id, DeviceCondition::Occasion));
    }
}
