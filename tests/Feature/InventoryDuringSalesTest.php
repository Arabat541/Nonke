<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\CancelSale;
use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\RecordInventoryCount;
use App\Actions\Stock\RecordInventoryScan;
use App\Actions\Stock\ReviewInventory;
use App\Actions\Stock\ValidateInventory;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\AfterSale;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\InventoryCount;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSales;
use Tests\TestCase;

/** Ventes pendant un inventaire ouvert : la validation corrige ce qui a bougé depuis le comptage. */
class InventoryDuringSalesTest extends TestCase
{
    use BuildsSales, RefreshDatabase;

    private Product $coque;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->coque = $this->productIn($this->a, null, 10);
    }

    private function open(): Inventory
    {
        $this->actAs($this->gerantA);

        return app(OpenInventory::class)->handle($this->gerantA, $this->a->id);
    }

    private function countCoques(Inventory $inventory, int $counted, ?string $reason = null): void
    {
        $this->actAs($this->gerantA);
        app(RecordInventoryCount::class)->handle($inventory, $this->coque->accessory_id, $counted, $reason);
    }

    private function scan(Inventory $inventory, string $imei): void
    {
        $this->actAs($this->gerantA);
        app(RecordInventoryScan::class)->handle($inventory, $imei);
    }

    private function review(Inventory $inventory): array
    {
        return app(ReviewInventory::class)->handle($inventory);
    }

    private function line(array $lines, string $type, int $id): array
    {
        return collect($lines)->first(fn ($l) => $l['item_type'] === $type && $l['item_id'] === $id);
    }

    private function validate(Inventory $inventory): Inventory
    {
        $this->actAs($this->gerantA);

        return app(ValidateInventory::class)->handle($this->gerantA, $inventory);
    }

    /** Vente payée de $quantity coques (3 000 l'unité). */
    private function sellCoques(int $quantity): Sale
    {
        return $this->sell([
            'accessories' => [['product_id' => $this->coque->id, 'quantity' => $quantity]],
            'payments' => [['method' => 'especes', 'amount' => 3000 * $quantity]],
        ]);
    }

    private function adjustments(): int
    {
        return StockMovement::withoutGlobalScopes()->where('type', MovementType::Ajustement)->count();
    }

    /** Vente payée d'un appareil avec garantie, et son SAV ouvert. */
    private function openAfterSaleFor(Device $device): AfterSale
    {
        $this->sell(['warranty_days' => 30, 'imeis' => [$device->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $this->actAs($this->vendeurA);

        return app(OpenAfterSale::class)->handle($this->vendeurA, $device->fresh(), 'Ne charge plus', (string) Str::uuid());
    }

    private function exchange(AfterSale $afterSale, Device $replacement): AfterSale
    {
        $this->actAs($this->gerantA);

        return app(ExchangeDevice::class)->handle($this->gerantA, $afterSale, $replacement->imei, [], (string) Str::uuid());
    }

    private function refund(AfterSale $afterSale): AfterSale
    {
        $this->actAs($this->gerantA);

        return app(RefundAfterSale::class)->handle($this->gerantA, $afterSale, CashPlace::Tiroir, CashBucket::Especes, null);
    }

    public function test_compter_10_vendre_2_valider_donne_8(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->sellCoques(2);

        $line = $this->line($this->review($inventory), 'product', $this->coque->id);
        $this->assertSame([10, -2, 8, 0, 'ok'], [$line['counted'], $line['moved'], $line['expected'], $line['difference'], $line['outcome']]);

        $this->validate($inventory);
        $this->assertSame(8, $this->coque->fresh()->quantity);
        $this->assertSame(0, $this->adjustments());
        $this->assertSame(-2, $inventory->lines()->where('item_type', 'product')->sole()->moved);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_vente_en_attente_puis_abandon_apres_comptage(): void
    {
        $inventory = $this->open();
        $sale = $this->sell(['accessories' => [['product_id' => $this->coque->id, 'quantity' => 2]], 'discount' => 1000]);
        $this->assertSame(SaleStatus::EnAttente, $sale->status);
        $this->countCoques($inventory, 8);

        $this->actAs($this->vendeurA);
        app(AbandonSale::class)->handle($this->vendeurA, $sale);
        $this->assertSame(10, $this->coque->fresh()->quantity);

        $line = $this->line($this->review($inventory), 'product', $this->coque->id);
        $this->assertSame([2, 0], [$line['moved'], $line['difference']]);

        $this->validate($inventory);
        $this->assertSame(10, $this->coque->fresh()->quantity);
        $this->assertSame(0, $this->adjustments());
        $this->assertQuantitiesMatchMovements();
    }

    public function test_vente_apres_comptage_puis_annulation(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $sale = $this->sellCoques(2);
        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $sale, 'Erreur de caisse');

        $line = $this->line($this->review($inventory), 'product', $this->coque->id);
        $this->assertSame([0, 0, 'ok'], [$line['moved'], $line['difference'], $line['outcome']]);

        $this->validate($inventory);
        $this->assertSame(10, $this->coque->fresh()->quantity);
        $this->assertSame(0, $this->adjustments());
    }

    public function test_recompter_apres_une_vente_remet_le_repere(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->sellCoques(2);
        $this->countCoques($inventory, 8);

        $line = $this->line($this->review($inventory), 'product', $this->coque->id);
        $this->assertSame([8, 0, 0], [$line['counted'], $line['moved'], $line['difference']]);
    }

    public function test_changer_le_motif_ne_bouge_pas_le_repere(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $mark = InventoryCount::sole()->movement_mark;
        $this->assertNotNull($mark);
        $this->sellCoques(2);
        $this->countCoques($inventory, 10, 'Recompté au fond du carton');

        $this->assertSame($mark, InventoryCount::sole()->movement_mark);
        $this->assertSame('Recompté au fond du carton', InventoryCount::sole()->reason);
        $this->assertSame(-2, $this->line($this->review($inventory), 'product', $this->coque->id)['moved']);
    }

    public function test_appareil_reserve_au_comptage_puis_abandonne_non_lu_est_non_verifie(): void
    {
        $phone = $this->deviceIn($this->a);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $sale = $this->sell(['imeis' => [$phone->imei], 'discount' => 20000]);
        $this->assertSame(DeviceStatus::Reserve, $phone->fresh()->status);
        $this->actAs($this->vendeurA);
        app(AbandonSale::class)->handle($this->vendeurA, $sale);

        $this->assertSame('non_verifie', $this->line($this->review($inventory), 'device', $phone->id)['outcome']);

        $this->validate($inventory);
        $this->assertSame(DeviceStatus::EnStock, $phone->fresh()->status);
        $this->assertFalse(StockMovement::withoutGlobalScopes()->where('type', MovementType::Perte)->exists());
        $this->assertSame('non_verifie', $inventory->lines()->where('item_type', 'device')->sole()->outcome);
    }

    public function test_imei_lu_puis_vendu_est_sorti(): void
    {
        $phone = $this->deviceIn($this->a);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->scan($inventory, $phone->imei);
        $sale = $this->sell(['imeis' => [$phone->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);

        $line = $this->line($this->review($inventory), 'device', $phone->id);
        $this->assertSame('sorti', $line['outcome']);
        $this->assertSame('Vendu ou réservé : '.$sale->displayNumber(), $line['label']);

        $this->validate($inventory);
        $this->assertSame(DeviceStatus::Vendu, $phone->fresh()->status);
        $this->assertSame(0, $this->adjustments());
        $this->assertSame('sorti', $inventory->lines()->where('item_type', 'device')->sole()->outcome);
        $this->assertSame(0, $inventory->lines()->where('outcome', 'inconnu')->count());
    }

    public function test_appareil_non_lu_sans_mouvement_reste_perdu(): void
    {
        $phone = $this->deviceIn($this->a);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->sellCoques(1);

        $this->assertSame('perdu', $this->line($this->review($inventory), 'device', $phone->id)['outcome']);
        $this->validate($inventory);
        $this->assertSame(DeviceStatus::Perdu, $phone->fresh()->status);
    }

    public function test_inventaire_ouvert_avant_la_mise_a_jour_sans_repere(): void
    {
        $phone = $this->deviceIn($this->a);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $sale = $this->sell(['imeis' => [$phone->imei], 'discount' => 20000]);
        $this->actAs($this->vendeurA);
        app(AbandonSale::class)->handle($this->vendeurA, $sale);
        $this->sellCoques(2);
        $inventory->forceFill(['opened_movement_id' => null])->save();
        InventoryCount::query()->update(['movement_mark' => null]);

        $lines = $this->review($inventory);
        $line = $this->line($lines, 'product', $this->coque->id);
        $this->assertSame([0, 2, 'ajuste'], [$line['moved'], $line['difference'], $line['outcome']]);
        $this->assertSame('perdu', $this->line($lines, 'device', $phone->id)['outcome']);

        $this->countCoques($inventory, 10, 'Ancien calcul');
        InventoryCount::query()->update(['movement_mark' => null]);
        $this->validate($inventory);
        $this->assertSame(10, $this->coque->fresh()->quantity);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_quantite_egale_somme_des_mouvements(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 9, 'Casse');
        $this->sellCoques(3);
        $pending = $this->sell(['accessories' => [['product_id' => $this->coque->id, 'quantity' => 1]], 'discount' => 1000]);
        $this->assertSame(SaleStatus::EnAttente, $pending->status);

        $this->validate($inventory);

        // Compté 9, vendu 3 et réservé 1 depuis : 5 en stock (une coque cassée).
        $this->assertSame(5, $this->coque->fresh()->quantity);
        $this->assertSame(-1, StockMovement::withoutGlobalScopes()->where('type', MovementType::Ajustement)->sole()->quantity);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_revue_et_resultat_affichent_compte_vendu_attendu(): void
    {
        $lost = $this->deviceIn($this->a);
        $sold = $this->deviceIn($this->a);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->scan($inventory, $sold->imei);
        $this->sellCoques(2);
        $sale = $this->sell(['imeis' => [$sold->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $pending = $this->sell(['imeis' => [$lost->imei], 'discount' => 20000]);
        $this->actAs($this->vendeurA);
        app(AbandonSale::class)->handle($this->vendeurA, $pending);

        $this->actAs($this->gerantA);
        $this->get("/inventaires/{$inventory->id}/revue")->assertOk()
            ->assertSee('Compté 10 · Vendu / rendu depuis −2 · Attendu 8')
            ->assertSee('pendant l', false)->assertSee('inventaire, non vérifié')
            ->assertSee('Vendu ou réservé : '.$sale->displayNumber());

        $this->post("/inventaires/{$inventory->id}/valider")->assertRedirect("/inventaires/{$inventory->id}");
        $this->get("/inventaires/{$inventory->id}")->assertOk()
            ->assertSee('Compté 10 · Vendu / rendu depuis −2 · Attendu 8')
            ->assertSee('pendant l', false)->assertSee('inventaire, non vérifié')
            ->assertSee('Vendu ou réservé : '.$sale->displayNumber());
    }

    public function test_comptage_inferieur_aux_ventes_depuis_demande_un_recomptage(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 2, 'Casse');
        $this->sellCoques(3);
        $movements = StockMovement::withoutGlobalScopes()->count();

        $this->assertSame('a_recompter', $this->line($this->review($inventory), 'product', $this->coque->id)['outcome']);
        $this->actAs($this->gerantA);
        $this->get("/inventaires/{$inventory->id}/revue")->assertOk()->assertSee('Comptage inférieur aux ventes faites depuis : recomptez cet article');

        try {
            $this->validate($inventory);
            $this->fail('La validation aurait dû demander un recomptage.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey("counts.{$this->coque->accessory_id}", $e->errors);
        }
        $this->assertSame(7, $this->coque->fresh()->quantity);
        $this->assertSame($movements, StockMovement::withoutGlobalScopes()->count());
        $this->assertTrue($inventory->fresh()->isOpen());
        $this->assertSame(0, $inventory->lines()->count());

        $this->countCoques($inventory, 6, 'Casse');
        $this->validate($inventory);
        $this->assertSame(6, $this->coque->fresh()->quantity);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_appareil_vendu_avant_l_ouverture_et_lu_reste_inconnu(): void
    {
        $phone = $this->deviceIn($this->a);
        $this->sell(['imeis' => [$phone->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->scan($inventory, $phone->imei);

        $lines = collect($this->review($inventory));
        $this->assertSame(1, $lines->where('outcome', 'inconnu')->count());
        $this->assertSame(0, $lines->where('outcome', 'sorti')->count());
    }

    public function test_articles_reserves_par_une_vente_en_attente_sont_signales_a_la_revue(): void
    {
        $sale = $this->sell(['accessories' => [['product_id' => $this->coque->id, 'quantity' => 2]], 'discount' => 1000]);
        $this->assertSame(SaleStatus::EnAttente, $sale->status);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);

        $line = $this->line($this->review($inventory), 'product', $this->coque->id);
        $this->assertSame([2, 'ajuste'], [$line['difference'], $line['outcome']]);
        $this->assertSame([['number' => $sale->displayNumber(), 'quantity' => 2]], $line['reserved']);

        $this->actAs($this->gerantA);
        $this->get("/inventaires/{$inventory->id}/revue")->assertOk()->assertSee('dont 2 réservés')->assertSee('vente en attente n° '.$sale->id);
        $this->get("/inventaires/{$inventory->id}/comptage")->assertOk()->assertSee('Ne comptez pas les articles mis de côté pour une vente en attente.');
    }

    public function test_appareil_reserve_avant_l_ouverture_puis_lu_est_sorti(): void
    {
        $phone = $this->deviceIn($this->a);
        $sale = $this->sell(['imeis' => [$phone->imei], 'discount' => 20000]);
        $this->assertSame(DeviceStatus::Reserve, $phone->fresh()->status);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->scan($inventory, $phone->imei);

        $line = $this->line($this->review($inventory), 'device', $phone->id);
        $this->assertSame('sorti', $line['outcome']);
        $this->assertSame('Vendu ou réservé : '.$sale->displayNumber(), $line['label']);
    }

    public function test_recompter_la_meme_quantite_avec_force_bouge_le_repere(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 2, 'Casse');
        $this->sellCoques(3);
        $this->assertSame('a_recompter', $this->line($this->review($inventory), 'product', $this->coque->id)['outcome']);

        $this->actAs($this->gerantA);
        app(RecordInventoryCount::class)->handle($inventory, $this->coque->accessory_id, 2, 'Casse');
        $this->assertSame('a_recompter', $this->line($this->review($inventory), 'product', $this->coque->id)['outcome']);

        app(RecordInventoryCount::class)->handle($inventory, $this->coque->accessory_id, 2, 'Casse', true);
        $line = $this->line($this->review($inventory), 'product', $this->coque->id);
        $this->assertNotSame('a_recompter', $line['outcome']);
        $this->assertSame(0, $line['moved']);

        $this->validate($inventory);
        $this->assertSame(2, $this->coque->fresh()->quantity);
    }

    public function test_revue_sans_requete_par_ligne(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $queries = function () use ($inventory) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->review($inventory);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $before = $queries();

        $this->actAs($this->gerantA);
        foreach (range(1, 5) as $i) {
            $product = $this->productIn($this->a, Accessory::factory()->create(), 5);
            app(RecordInventoryCount::class)->handle($inventory, $product->accessory_id, 5, null);
        }
        $this->sellCoques(1);

        $this->assertSame($before, $queries());
    }

    /**
     * Un modèle périmé (inventaire validé depuis) est refusé. Que ce contrôle se fasse sous le verrou
     * n'est pas prouvé ici : il faudrait deux connexions concurrentes.
     */
    public function test_comptage_refuse_sur_un_inventaire_valide_entre_temps(): void
    {
        $inventory = $this->open();
        $stale = Inventory::withoutGlobalScope('shop')->find($inventory->id);
        $this->countCoques($inventory, 10);
        $this->validate($inventory);

        $this->actAs($this->gerantA);
        $this->expectException(StockRuleViolation::class);
        app(RecordInventoryCount::class)->handle($stale, $this->coque->accessory_id, 3, null);
    }

    public function test_valeur_de_l_ecart_absente_des_lignes_sans_effet(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->sellCoques(2);
        $this->validate($inventory);
        $line = $inventory->lines()->where('item_type', 'product')->first();
        $this->assertSame(0, $line->difference);
        $this->assertNotSame(0, $line->moved);
        $line->update(['unit_cost' => 1000]);

        $this->actingAs($this->patron)->get("/inventaires/{$inventory->id}")->assertOk()->assertSee($this->coque->accessory->name)
            ->assertDontSee('· '.fcfa(0));
    }

    public function test_validation_http_refusee_avec_une_ligne_a_recompter(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 2);
        $this->sellCoques(3);
        $this->actAs($this->gerantA);

        $key = "counts.{$this->coque->accessory_id}";
        $this->from("/inventaires/{$inventory->id}/revue")->post("/inventaires/{$inventory->id}/valider")
            ->assertRedirect("/inventaires/{$inventory->id}/revue")->assertSessionHasErrors($key);
        $this->followingRedirects()->get("/inventaires/{$inventory->id}/revue")
            ->assertSee('recomptez cet article');
        $this->assertTrue($inventory->fresh()->isOpen());
    }

    public function test_recomptage_depuis_la_revue_confirme_et_revient_a_la_revue(): void
    {
        $inventory = $this->open();
        $this->countCoques($inventory, 2);
        $this->sellCoques(3);
        $this->actAs($this->gerantA);

        $this->get("/inventaires/{$inventory->id}/revue")->assertOk()
            ->assertSee('name="recount" value="1"', false)->assertSee('Recompter');
        $this->post("/inventaires/{$inventory->id}/comptes", ['accessory_id' => $this->coque->accessory_id, 'counted' => 6, 'recount' => 1])
            ->assertRedirect("/inventaires/{$inventory->id}/revue")->assertSessionHas('status', 'Comptage enregistré.');
    }

    public function test_remplacant_lu_puis_sorti_en_sav_est_sorti(): void
    {
        $returned = $this->deviceIn($this->a);
        $replacement = $this->deviceIn($this->a);
        $afterSale = $this->openAfterSaleFor($returned);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->scan($inventory, $replacement->imei);
        $afterSale = $this->exchange($afterSale, $replacement);

        $line = $this->line($this->review($inventory), 'device', $replacement->id);
        $this->assertSame(['sorti', 0], [$line['outcome'], $line['difference']]);
        $this->assertSame('Échangé en SAV : '.$afterSale->number, $line['label']);

        $this->validate($inventory);
        $this->assertSame(DeviceStatus::Vendu, $replacement->fresh()->status);
        $this->assertSame(0, $this->adjustments());
        $this->assertFalse(StockMovement::withoutGlobalScopes()->where('type', MovementType::Perte)->exists());
    }

    public function test_remplacant_deja_vendu_autrefois_porte_le_libelle_du_sav(): void
    {
        $replacement = $this->deviceIn($this->a);
        $this->refund($this->openAfterSaleFor($replacement));
        $replacement->refresh()->update(['status' => DeviceStatus::EnStock, 'sale_price' => 250000]);
        $afterSale = $this->openAfterSaleFor($this->deviceIn($this->a));
        $inventory = $this->open();
        $this->scan($inventory, $replacement->imei);
        $afterSale = $this->exchange($afterSale, $replacement);

        $this->assertSame('Échangé en SAV : '.$afterSale->number, $this->line($this->review($inventory), 'device', $replacement->id)['label']);
    }

    public function test_appareil_retourne_apres_ouverture_lu_est_present(): void
    {
        $phone = $this->deviceIn($this->a);
        $afterSale = $this->openAfterSaleFor($phone);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->refund($afterSale);
        $this->scan($inventory, $phone->imei);

        $lines = $this->review($inventory);
        $line = $this->line($lines, 'device', $phone->id);
        $this->assertSame(['ok', 0], [$line['outcome'], $line['difference']]);
        $this->assertNotContains('inconnu', array_column($lines, 'outcome'));

        $this->validate($inventory);
        $this->assertSame(DeviceStatus::AReparer, $phone->fresh()->status);
        $this->assertSame(0, $this->adjustments());
    }

    public function test_appareil_retourne_apres_ouverture_non_lu_est_non_verifie(): void
    {
        $phone = $this->deviceIn($this->a);
        $afterSale = $this->openAfterSaleFor($phone);
        $inventory = $this->open();
        $this->countCoques($inventory, 10);
        $this->refund($afterSale);

        $this->assertSame('non_verifie', $this->line($this->review($inventory), 'device', $phone->id)['outcome']);

        $this->validate($inventory);
        $this->assertSame(DeviceStatus::AReparer, $phone->fresh()->status);
        $this->assertSame(0, $this->adjustments());
        $this->assertFalse(StockMovement::withoutGlobalScopes()->where('type', MovementType::Perte)->exists());
    }
}
