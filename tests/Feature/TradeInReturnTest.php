<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\FinishRepair;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\AfterSales\StartRepair;
use App\Actions\Sales\CancelSale;
use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\RecordInventoryScan;
use App\Actions\Stock\ReviewInventory;
use App\Actions\Stock\SendTransfer;
use App\Enums\AfterSaleStatus;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTradeIns;
use Tests\TestCase;

/** Retour en arrière d'un troc : annulation, SAV, inventaire. Jamais d'argent sans l'ancien téléphone. */
class TradeInReturnTest extends TestCase
{
    use BuildsTradeIns, RefreshDatabase;

    private const OLD = '356938035643809';

    private PhoneModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->model = PhoneModel::factory()->create();
        // Le patron seul annule par défaut.
        foreach ([$this->gerantA, $this->gerantB] as $gerant) {
            $gerant->givePermissionTo('ventes.annuler');
        }
    }

    private function phone(array $attributes = [], ?Shop $shop = null): Device
    {
        return $this->deviceIn($shop ?? $this->a, $attributes + [
            'sale_price' => 150000, 'acquisition_cost' => 110000, 'phone_model_id' => $this->model->id, 'condition' => 'neuf', 'storage' => '128 Go',
        ]);
    }

    /** L'ancien téléphone est revendu à quelqu'un d'autre. */
    private function resellOld(): void
    {
        $this->deviceByImei(self::OLD)->update(['status' => DeviceStatus::PretAVendre, 'sale_price' => 130000]);
        $this->sell(['imeis' => [self::OLD], 'payments' => $this->cash(130000)]);
    }

    private function cancel(Sale $sale, ?User $actor = null): Sale
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(CancelSale::class)->handle($actor, $sale, 'Client pas content');
    }

    private function openSav(Device $device, ?User $actor = null): AfterSale
    {
        $actor ??= $this->vendeurA;
        $this->actAs($actor);

        return app(OpenAfterSale::class)->handle($actor, $device->fresh(), 'Ne charge plus', (string) Str::uuid());
    }

    private function giveBack(AfterSale $sav): AfterSale
    {
        $this->actAs($this->gerantA);

        return app(RefundAfterSale::class)->handle($this->gerantA, $sav, CashPlace::Tiroir, CashBucket::Especes, null);
    }

    private function exchange(AfterSale $sav, Device $replacement, int $complement = 0): AfterSale
    {
        $this->actAs($this->gerantA);

        return app(ExchangeDevice::class)->handle($this->gerantA, $sav, $replacement->imei, $this->cash($complement), (string) Str::uuid());
    }

    /** Refus sans aucun mouvement de stock ni de caisse. */
    private function refused(string $key, callable $do): string
    {
        $count = fn () => [StockMovement::withoutGlobalScopes()->count(), CashMovement::withoutGlobalScopes()->count()];
        $before = $count();
        try {
            $do();
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($key, $e->errors, json_encode($e->errors));
            $this->assertSame($before, $count());

            return $e->errors[$key];
        }
        $this->fail('Refus attendu.');
    }

    // --- Annulation --------------------------------------------------------------------------------------

    public function test_annulation_rend_l_ancien_telephone_et_le_complement(): void
    {
        $phone = $this->phone();
        $sale = $this->cancel($this->trade($phone));

        $this->assertSame(SaleStatus::Annulee, $sale->status);
        $this->assertSame(DeviceStatus::EnStock, $phone->fresh()->status);
        $old = $this->deviceByImei(self::OLD);
        $this->assertSame(DeviceStatus::RenduClient, $old->status);
        $this->assertNotNull($sale->fresh()->tradeIn->returned_at);
        $this->assertSame([MovementType::Troc, MovementType::TrocRendu], $old->movements()->orderBy('id')->pluck('type')->all());
        $this->assertSame(0, (int) $old->movements()->sum('quantity'));
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->assertSame(0, $sale->netPaid());
        $this->assertPaymentsMatchCash();
    }

    public function test_ancien_telephone_repare_est_rendu_quand_meme(): void
    {
        $sale = $this->trade($this->phone());
        $this->deviceByImei(self::OLD)->update(['status' => DeviceStatus::PretAVendre, 'repair_cost' => 15000, 'sale_price' => 140000]);
        $this->cancel($sale);

        $this->assertSame(DeviceStatus::RenduClient, $this->deviceByImei(self::OLD)->status);
        $this->assertSame(0, $this->drawer($this->a)['especes']);
    }

    public function test_ancien_telephone_revendu_annulation_refusee(): void
    {
        $sale = $this->trade($this->phone());
        $this->resellOld();

        $this->assertStringContainsString("aucun argent n'est rendu", $this->refused('sale', fn () => $this->cancel($sale)));
        $this->assertSame(SaleStatus::Payee, $sale->fresh()->status);
    }

    public function test_ancien_telephone_transfere(): void
    {
        $sale = $this->trade($this->phone());
        $old = $this->deviceByImei(self::OLD);
        $old->update(['status' => DeviceStatus::PretAVendre]);
        $move = function (Shop $from, Shop $to) use ($old) {
            $this->actAs($this->patron);
            $transfer = app(SendTransfer::class)->handle($this->patron, [
                'from_shop_id' => $from->id, 'to_shop_id' => $to->id, 'imeis' => [$old->imei],
                'idempotency_key' => (string) Str::uuid(),
            ]);
            app(ReceiveTransfer::class)->handle($this->patron, $transfer, []);
        };

        $move($this->a, $this->b);
        $this->refused('sale', fn () => $this->cancel($sale));
        $move($this->b, $this->a);
        $this->assertSame(SaleStatus::Annulee, $this->cancel($sale)->status);
    }

    public function test_telephone_vendu_ici_retrouve_sa_garantie(): void
    {
        $sold = $this->phone();
        $this->sell(['imeis' => [$sold->imei], 'warranty_days' => 60, 'payments' => $this->cash(150000)]);
        $this->cancel($this->trade($this->phone(), ['imei' => $sold->imei]));

        $this->assertSame(DeviceStatus::Vendu, $sold->fresh()->status);
        $this->assertSame(AfterSaleStatus::Ouvert, $this->openSav($sold)->status);
    }

    public function test_fiche_rendue_se_rouvre_au_troc_suivant(): void
    {
        $first = $this->trade($this->phone());
        $this->cancel($first);
        $second = $this->trade($this->phone());

        $this->assertSame($first->tradeIn->device_id, $second->tradeIn->device_id);
        $this->assertNull($second->tradeIn->previous_status);
        $this->assertSame(DeviceStatus::AReparer, $this->deviceByImei(self::OLD)->status);
    }

    // --- SAV ---------------------------------------------------------------------------------------------

    public function test_sav_rend_l_ancien_telephone_avec_le_complement(): void
    {
        $phone = $this->phone();
        $sale = $this->trade($phone);
        $sav = $this->openSav($phone);
        $this->assertSame(50000, $sav->refundableAmount());
        $sav = $this->giveBack($sav);

        $this->assertSame([AfterSaleStatus::Termine, 50000, 'Ancien téléphone rendu'], [$sav->status, $sav->refund_amount, $sav->decisionLabel()]);
        $this->assertSame(DeviceStatus::RenduClient, $this->deviceByImei(self::OLD)->status);
        $this->assertSame(DeviceStatus::AReparer, $phone->fresh()->status);
        $this->assertSame(0, $sale->netPaid());
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->assertPaymentsMatchCash();
    }

    public function test_sav_ancien_telephone_parti_aucun_argent(): void
    {
        $phone = $this->phone();
        $this->trade($phone);
        $this->resellOld();
        $sav = $this->openSav($phone);

        $this->refused('after_sale', fn () => $this->giveBack($sav));
        $this->assertSame(AfterSaleStatus::Ouvert, $sav->fresh()->status);
        $this->assertSame(180000, $this->drawer($this->a)['especes']);
    }

    public function test_reparation_aux_frais_de_la_boutique(): void
    {
        $phone = $this->phone();
        $this->trade($phone);
        $sav = $this->openSav($phone);
        $this->actAs($this->gerantA);
        $sav = app(StartRepair::class)->handle($this->gerantA, $sav, null);
        app(FinishRepair::class)->handle($this->gerantA, $sav, 8000, CashPlace::Tiroir, CashBucket::Especes, null);

        $this->assertSame(42000, $this->drawer($this->a)['especes']);
        $this->assertSame(DeviceStatus::Vendu, $phone->fresh()->status);
    }

    public function test_echange_identique_sans_complement(): void
    {
        foreach ([190000, 120000] as $i => $price) {
            $phone = $this->phone();
            $this->trade($phone, ['imei' => ['356938035643809', '490154203237518'][$i]]);
            $twin = $this->phone(['sale_price' => $price, 'storage' => '128go']);
            $sav = $this->exchange($this->openSav($phone), $twin);

            $this->assertSame([0, $price], [$sav->complement, $sav->replacement_price]);
            $this->assertSame(DeviceStatus::Vendu, $twin->fresh()->status);
        }
        $this->assertSame(100000, $this->drawer($this->a)['especes']);
    }

    public function test_echange_autre_telephone_suit_la_regle_habituelle(): void
    {
        $phone = $this->phone();
        $this->trade($phone);
        $sav = $this->openSav($phone);

        foreach ([['storage' => '256 Go'], ['condition' => 'occasion'], ['phone_model_id' => PhoneModel::factory()->create()->id]] as $different) {
            $this->refused('imei', fn () => $this->exchange($sav, $this->phone($different + ['sale_price' => 149999])));
        }
        $sav = $this->exchange($sav, $this->phone(['storage' => '256 Go', 'sale_price' => 170000]), 20000);
        $this->assertSame(20000, $sav->complement);
    }

    public function test_vente_normale_garde_sa_regle_d_echange(): void
    {
        $phone = $this->phone();
        $this->sell(['imeis' => [$phone->imei], 'warranty_days' => 30, 'payments' => $this->cash(150000)]);
        $sav = $this->openSav($phone);
        $this->assertSame(150000, $sav->refundableAmount());
        $this->refused('imei', fn () => $this->exchange($sav, $this->phone(['sale_price' => 149999])));
    }

    public function test_remplacant_rendu_avec_tous_les_complements(): void
    {
        $phone = $this->phone();
        $sale = $this->trade($phone);
        $other = $this->phone(['storage' => '256 Go', 'sale_price' => 170000]);
        $this->exchange($this->openSav($phone), $other, 20000);
        $sav = $this->giveBack($this->openSav($other));

        $this->assertSame(70000, $sav->refund_amount);
        $this->assertSame(0, $sale->netPaid());
        $this->assertSame(DeviceStatus::RenduClient, $this->deviceByImei(self::OLD)->status);
        $this->assertPaymentsMatchCash();
    }

    public function test_autre_telephone_hors_garantie(): void
    {
        $phone = $this->phone();
        $sale = $this->trade($phone, [], ['warranty_days' => 0]);

        // Ancien téléphone présent : on annule, pas de SAV hors garantie.
        $this->assertFalse(OpenAfterSale::warrantyWaived($this->gerantA, $sale));
        $this->refused('imei', fn () => $this->openSav($phone, $this->gerantA));

        $this->resellOld();
        $this->refused('imei', fn () => $this->openSav($phone, $this->vendeurA));
        $this->actAs($this->gerantB);
        $this->assertFalse(OpenAfterSale::warrantyWaived($this->gerantB, $sale->fresh()));
        $sav = $this->exchange($this->openSav($phone, $this->gerantA), $this->phone());
        $this->assertSame(AfterSaleStatus::Termine, $sav->status);
        $this->assertPaymentsMatchCash();
    }

    // --- Inventaire --------------------------------------------------------------------------------------

    public function test_inventaire_ouvert_pendant_un_troc(): void
    {
        $this->actAs($this->gerantA);
        $inventory = app(OpenInventory::class)->handle($this->gerantA, $this->a->id);
        $sale = $this->trade($this->phone());
        $outcome = fn () => collect(app(ReviewInventory::class)->handle($inventory->fresh()))->firstWhere('imei', self::OLD);

        $this->assertSame('non_verifie', $outcome()['outcome']);

        $this->cancel($sale);
        $this->assertNull($outcome());
        app(RecordInventoryScan::class)->handle($inventory, self::OLD);
        $this->assertSame(['sorti', 'Rendu au client : '.$sale->number], [$outcome()['outcome'], $outcome()['label']]);
    }
}
