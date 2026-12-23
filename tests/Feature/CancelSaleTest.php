<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\AfterSales\StartRepair;
use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\CancelSale;
use App\Actions\Stock\RecordPurchase;
use App\Actions\Suppliers\AnswerSupplierReturnLine;
use App\Actions\Suppliers\SendSupplierReturn;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Enums\SupplierReturnOutcome;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\AfterSale;
use App\Models\Device;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Supplier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class CancelSaleTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    private Device $phone;

    private Product $cable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->phone = $this->deviceIn($this->a, ['status' => DeviceStatus::PretAVendre]);
        $this->cable = $this->productIn($this->a);
    }

    /** Vente payée 256 000 : 200 000 espèces + 56 000 Wave. */
    private function paid(): Sale
    {
        return $this->sell([
            'imeis' => [$this->phone->imei],
            'accessories' => [['product_id' => $this->cable->id, 'quantity' => 2]],
            'payments' => [
                ['method' => 'especes', 'amount' => 200000],
                ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'WAVE123', 'amount' => 56000],
            ],
        ]);
    }

    public function test_le_patron_annule_avec_motif(): void
    {
        $sale = $this->paid();
        $this->assertSame(SaleStatus::Payee, $sale->status);
        $this->assertSame(256000, $sale->netPaid());

        $this->actAs($this->patron);
        $this->assertTrue(CancelSale::allowed($this->patron, $sale));
        $sale = app(CancelSale::class)->handle($this->patron, $sale, '  Client mécontent  ');

        $this->assertSame(SaleStatus::Annulee, $sale->status);
        $this->assertSame($this->patron->id, $sale->cancelled_by);
        $this->assertNotNull($sale->cancelled_at);
        $this->assertSame('Client mécontent', $sale->cancellation_reason);
        $this->assertSame(DeviceStatus::PretAVendre, $this->phone->fresh()->status);
        $this->assertSame(10, $this->cable->fresh()->quantity);
        $this->assertSame(2, StockMovement::withoutGlobalScopes()
            ->where('type', MovementType::Annulation)->where('reason', 'Client mécontent')
            ->where('document_id', $sale->id)->count());

        $refunds = Payment::withoutGlobalScopes()->where('sale_id', $sale->id)
            ->where('kind', PaymentKind::Remboursement)->orderBy('id')->get();
        $this->assertCount(2, $refunds);
        $this->assertSame(200000, $refunds[0]->amount);
        $this->assertSame('especes', $refunds[0]->method->value);
        $this->assertSame(56000, $refunds[1]->amount);
        $this->assertSame('mobile_money', $refunds[1]->method->value);
        $this->assertSame('wave', $refunds[1]->network->value);
        $this->assertSame('WAVE123', $refunds[1]->reference);
        $this->assertSame(0, $sale->netPaid());

        $log = Activity::withoutGlobalScopes()->where('description', 'Vente annulée')
            ->where('subject_type', 'sale')->where('subject_id', $sale->id)->first();
        $this->assertSame('Client mécontent', $log->properties['reason']);
        $this->assertSame(256000, $log->properties['refunded']);
    }

    public function test_motif_obligatoire(): void
    {
        $sale = $this->paid();
        $this->actAs($this->patron);

        foreach (['', '   ', str_repeat('x', 256)] as $reason) {
            try {
                app(CancelSale::class)->handle($this->patron, $sale, $reason);
                $this->fail('Motif invalide accepté.');
            } catch (StockRuleViolation $e) {
                $this->assertArrayHasKey('reason', $e->errors);
            }
        }
        $this->assertSame(SaleStatus::Payee, $sale->fresh()->status);
    }

    public function test_le_vendeur_sans_droit_ne_peut_pas_annuler(): void
    {
        $sale = $this->paid();
        $this->actAs($this->vendeurA);

        $this->assertFalse(CancelSale::allowed($this->vendeurA, $sale));
        try {
            app(CancelSale::class)->handle($this->vendeurA, $sale, 'Erreur');
            $this->fail('Annulation par un vendeur acceptée.');
        } catch (AuthorizationException) {
            $this->assertSame(SaleStatus::Payee, $sale->fresh()->status);
        }
    }

    public function test_le_gerant_sans_droit_ne_peut_pas_annuler(): void
    {
        $sale = $this->paid();
        $this->actAs($this->gerantA);

        $this->assertFalse(CancelSale::allowed($this->gerantA, $sale));
        $this->expectException(AuthorizationException::class);
        app(CancelSale::class)->handle($this->gerantA, $sale, 'Erreur');
    }

    public function test_un_gerant_avec_le_droit_annule_dans_sa_boutique_seulement(): void
    {
        $this->gerantA->givePermissionTo('ventes.annuler');
        $this->gerantB->givePermissionTo('ventes.annuler');
        $sale = $this->paid();

        $this->actAs($this->gerantB);
        $this->assertFalse(CancelSale::allowed($this->gerantB, $sale));
        try {
            app(CancelSale::class)->handle($this->gerantB, $sale, 'Erreur');
            $this->fail('Annulation hors boutique acceptée.');
        } catch (AuthorizationException) {
            $this->assertSame(SaleStatus::Payee, $sale->fresh()->status);
        }

        $this->actAs($this->gerantA);
        $this->assertTrue(CancelSale::allowed($this->gerantA, $sale));
        $sale = app(CancelSale::class)->handle($this->gerantA, $sale, 'Erreur de saisie');
        $this->assertSame(SaleStatus::Annulee, $sale->status);
    }

    public function test_annuler_deux_fois_refuse(): void
    {
        $sale = $this->paid();
        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $sale, 'Erreur');

        // Objet périmé : le statut est revérifié après le verrou.
        try {
            app(CancelSale::class)->handle($this->patron, $sale, 'Encore');
            $this->fail('Double annulation acceptée.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('sale', $e->errors);
        }
        $this->assertFalse(CancelSale::allowed($this->patron, $sale->fresh()));
        $this->assertSame(2, Payment::withoutGlobalScopes()->where('kind', PaymentKind::Remboursement)->count());
        $this->assertSame(10, $this->cable->fresh()->quantity);
    }

    public function test_une_vente_en_attente_ne_s_annule_pas(): void
    {
        $sale = $this->sell([
            'imeis' => [$this->phone->imei],
            'discount' => 20000,
        ]);
        $this->assertSame(SaleStatus::EnAttente, $sale->status);

        $this->actAs($this->patron);
        $this->assertFalse(CancelSale::allowed($this->patron, $sale));
        try {
            app(CancelSale::class)->handle($this->patron, $sale, 'Erreur');
            $this->fail('Vente en attente annulée.');
        } catch (AuthorizationException) {
        }

        $this->assertTrue(AbandonSale::allowed($this->patron, $sale));
    }

    public function test_quantite_egale_somme_des_mouvements(): void
    {
        $sale = $this->paid();
        $this->assertQuantitiesMatchMovements();

        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $sale, 'Erreur');
        $this->assertQuantitiesMatchMovements();
    }

    /** Vente payée 260 000 avec garantie : appareil 250 000 + accessoire 10 000, payée 200 000 espèces + 60 000 Orange. */
    private function paidWithWarranty(): Sale
    {
        $accessory = $this->productIn($this->a, price: 10000);

        return $this->sell([
            'warranty_days' => 30,
            'imeis' => [$this->phone->imei],
            'accessories' => [['product_id' => $accessory->id, 'quantity' => 1]],
            'payments' => [
                ['method' => 'especes', 'amount' => 200000],
                ['method' => 'mobile_money', 'network' => 'orange', 'reference' => 'OM-1', 'amount' => 60000],
            ],
        ]);
    }

    private function openSav(Device $device): AfterSale
    {
        $this->actAs($this->vendeurA);

        return app(OpenAfterSale::class)->handle($this->vendeurA, $device->fresh(), 'Ne charge plus', (string) Str::uuid());
    }

    private function refundSav(AfterSale $afterSale, CashPlace $place = CashPlace::Tiroir): AfterSale
    {
        $this->actAs($this->gerantA);

        return app(RefundAfterSale::class)->handle($this->gerantA, $afterSale, $place, CashBucket::Especes, null);
    }

    private function assertCancelRefused(Sale $sale, string $field, string $message, CashPlace $place = CashPlace::Tiroir): void
    {
        $this->actAs($this->patron);
        try {
            app(CancelSale::class)->handle($this->patron, $sale, 'Erreur', $place);
            $this->fail('Annulation acceptée à tort.');
        } catch (StockRuleViolation $e) {
            $this->assertSame([$field => $message], $e->errors);
        }
        $this->assertSame(SaleStatus::Payee, $sale->fresh()->status);
    }

    private function refunds(Sale $sale)
    {
        return Payment::withoutGlobalScopes()->where('sale_id', $sale->id)->whereNull('after_sale_id')
            ->where('kind', PaymentKind::Remboursement)->orderBy('id')->get();
    }

    public function test_annulation_rembourse_le_net_par_poche(): void
    {
        $sale = $this->paidWithWarranty();
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 250000);
        $this->refundSav($this->openSav($this->phone), CashPlace::Coffre);
        $this->assertSame(10000, $sale->fresh()->netPaid());

        $this->actAs($this->patron);
        $sale = app(CancelSale::class)->handle($this->patron, $sale->fresh(), 'Client mécontent');

        $refunds = $this->refunds($sale);
        $this->assertCount(1, $refunds);
        $this->assertSame(10000, $refunds[0]->amount);
        $this->assertSame('mobile_money', $refunds[0]->method->value);
        $this->assertSame('orange', $refunds[0]->network->value);
        $this->assertSame('OM-1', $refunds[0]->reference);
        $this->assertSame(0, $sale->netPaid());
        $this->assertSame(0, Payment::withoutGlobalScopes()->where('amount', '<=', 0)->count());
        $this->assertSame(['especes' => 200000, 'orange' => 50000, 'mtn' => 0, 'moov' => 0, 'wave' => 0], $this->drawer($this->a));
        $this->assertSame(10000, Activity::withoutGlobalScopes()->where('description', 'Vente annulée')->sole()->properties['refunded']);
    }

    public function test_annulation_ne_remet_pas_en_stock_la_ligne_rendue(): void
    {
        $sale = $this->paidWithWarranty();
        $accessory = Product::withoutGlobalScopes()->findOrFail($sale->items()->where('item_type', 'product')->sole()->item_id);
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 250000);
        $this->refundSav($this->openSav($this->phone), CashPlace::Coffre);
        $this->assertSame(DeviceStatus::AReparer, $this->phone->fresh()->status);

        $this->actAs($this->patron);
        app(CancelSale::class)->handle($this->patron, $sale->fresh(), 'Erreur');

        $this->assertSame(DeviceStatus::AReparer, $this->phone->fresh()->status);
        $this->assertSame(10, $accessory->fresh()->quantity);
        $this->assertSame(0, StockMovement::withoutGlobalScopes()->where('type', MovementType::Annulation)
            ->where('item_type', 'device')->where('item_id', $this->phone->id)->count());
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('type', MovementType::Annulation)
            ->where('item_type', 'product')->where('item_id', $accessory->id)->count());
        $this->assertQuantitiesMatchMovements();
    }

    public function test_annulation_refusee_avec_un_sav_ouvert(): void
    {
        $sale = $this->paidWithWarranty();
        $afterSale = $this->openSav($this->phone);
        $message = 'Cette vente a un SAV en cours : traitez-le d\'abord.';

        $this->assertCancelRefused($sale, 'sale', $message);

        $this->actAs($this->gerantA);
        app(StartRepair::class)->handle($this->gerantA, $afterSale, null);
        $this->assertCancelRefused($sale, 'sale', $message);
        $this->assertSame(DeviceStatus::Vendu, $this->phone->fresh()->status);
        $this->assertCount(0, $this->refunds($sale));
    }

    public function test_annulation_refusee_apres_un_echange(): void
    {
        $sale = $this->paidWithWarranty();
        $replacement = $this->deviceIn($this->a, ['sale_price' => 250000]);
        $afterSale = $this->openSav($this->phone);
        $this->actAs($this->gerantA);
        app(ExchangeDevice::class)->handle($this->gerantA, $afterSale, $replacement->imei, [], (string) Str::uuid());

        $this->assertCancelRefused($sale, 'sale', 'Un appareil de cette vente a été échangé : elle ne peut plus être annulée.');
        $this->assertSame(DeviceStatus::Vendu, $replacement->fresh()->status);
    }

    public function test_annulation_depuis_le_coffre(): void
    {
        $sale = $this->paid();
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 200000);
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Wave, 56000);

        // Sans le droit du coffre : refusé, à l'action comme au formulaire.
        $this->gerantA->givePermissionTo('ventes.annuler');
        $this->gerantA->revokePermissionTo('caisse.coffre');
        $this->actAs($this->gerantA);
        $this->assertFalse(CancelSale::allowed($this->gerantA, $sale, CashPlace::Coffre));
        $this->assertTrue(CancelSale::allowed($this->gerantA, $sale, CashPlace::Tiroir));
        try {
            app(CancelSale::class)->handle($this->gerantA, $sale, 'Erreur', CashPlace::Coffre);
            $this->fail('Remboursement depuis le coffre sans droit accepté.');
        } catch (AuthorizationException) {
        }
        $this->patch(route('ventes.cancel', $sale), ['reason' => 'Erreur', 'place' => 'coffre'])
            ->assertSessionHasErrors('place');
        $this->assertSame(SaleStatus::Payee, $sale->fresh()->status);

        $this->actAs($this->patron);
        $this->patch(route('ventes.cancel', $sale), ['reason' => 'Erreur', 'place' => 'coffre'])
            ->assertSessionHasNoErrors();

        $this->assertSame(SaleStatus::Annulee, $sale->fresh()->status);
        $this->assertSame(0, array_sum($this->safe($this->a)));
        $this->assertSame(['especes' => 200000, 'orange' => 0, 'mtn' => 0, 'moov' => 0, 'wave' => 56000], $this->drawer($this->a));
    }

    public function test_annulation_refusee_si_le_tiroir_est_vide(): void
    {
        $sale = $this->paid();
        // L'argent de la vente est parti au coffre.
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, -200000);

        $this->assertCancelRefused($sale, 'amount', "Il n'y a que ".fcfa(0).' en espèces dans le tiroir.'
            ." Prenez-les dans le coffre ou passez de l'argent du coffre au tiroir.");
        $this->assertSame(DeviceStatus::Vendu, $this->phone->fresh()->status);
        $this->assertSame(8, $this->cable->fresh()->quantity);
        $this->assertCount(0, $this->refunds($sale));
    }

    public function test_le_net_paye_compte_les_complements_d_echange(): void
    {
        $sale = $this->sell([
            'warranty_days' => 30,
            'imeis' => [$this->phone->imei],
            'payments' => [['method' => 'especes', 'amount' => 250000]],
        ]);
        $replacement = $this->deviceIn($this->a, ['sale_price' => 280000]);
        $this->actAs($this->gerantA);
        app(ExchangeDevice::class)->handle($this->gerantA, $this->openSav($this->phone), $replacement->imei,
            [['method' => 'especes', 'amount' => 30000]], (string) Str::uuid());
        $this->assertSame(280000, $sale->fresh()->netPaid());

        $second = $this->refundSav($this->openSav($replacement));

        $this->assertSame(280000, $second->refund_amount);
        $this->assertSame(0, $sale->fresh()->netPaid());
    }

    /** Achète de nouveau l'appareil déjà vendu : sa ligne est rouverte sur cette facture. */
    private function buyAgain(Supplier $supplier): void
    {
        $this->actAs($this->patron);
        app(RecordPurchase::class)->handle($this->patron, [
            'shop_id' => $this->a->id, 'supplier_id' => $supplier->id, 'invoice_number' => null,
            'purchased_on' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
            'devices' => [[
                'phone_model_id' => $this->phone->phone_model_id, 'imei' => $this->phone->imei,
                'condition' => 'occasion', 'acquisition_cost' => 100000, 'sale_price' => 250000,
            ]],
        ]);
    }

    /** L'annulation est refusée en nommant l'IMEI, sans aucune écriture (accessoire et caisse compris). */
    private function assertCannotCancel(Sale $sale): void
    {
        $state = fn () => [
            $this->phone->fresh()->only('status', 'shop_id'), $this->cable->fresh()->quantity, $sale->fresh()->status,
            StockMovement::withoutGlobalScopes()->count(), Payment::withoutGlobalScopes()->count(), $this->drawer($this->a),
        ];
        $before = $state();
        $this->actAs($this->patron);

        try {
            app(CancelSale::class)->handle($this->patron, $sale, 'Erreur');
            $this->fail('Vente annulée alors que son appareil a changé de main.');
        } catch (StockRuleViolation $e) {
            $this->assertSame(['sale'], array_keys($e->errors));
            $this->assertStringContainsString($this->phone->imei, $e->errors['sale']);
            $this->assertStringNotContainsString($this->b->city, $e->errors['sale']);
        }
        $this->assertEquals($before, $state());
    }

    public function test_refusee_si_l_appareil_a_ete_rachete_puis_rendu_au_fournisseur(): void
    {
        $sale = $this->paid();
        $supplier = Supplier::factory()->create();
        $this->buyAgain($supplier);
        $this->assertCannotCancel($sale); // de nouveau en stock

        $return = app(SendSupplierReturn::class)->handle($this->patron, [
            'shop_id' => $this->a->id, 'supplier_id' => $supplier->id, 'reason' => 'Écran défectueux',
            'idempotency_key' => (string) Str::uuid(), 'imeis' => [$this->phone->imei],
        ]);
        $this->assertCannotCancel($sale);

        app(AnswerSupplierReturnLine::class)->handle($this->patron, $return->lines()->sole(), SupplierReturnOutcome::Avoir, ['idempotency_key' => (string) Str::uuid()]);
        $this->assertSame(DeviceStatus::Rendu, $this->phone->fresh()->status);
        $this->assertCannotCancel($sale);
    }

    public function test_refusee_si_l_appareil_a_ete_revendu(): void
    {
        $first = $this->paid();
        $this->buyAgain(Supplier::factory()->create());
        $second = $this->sell(['imeis' => [$this->phone->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $this->assertSame(DeviceStatus::Vendu, $this->phone->fresh()->status);

        $this->assertCannotCancel($first);

        // La vente en cours de l'appareil, elle, s'annule normalement.
        app(CancelSale::class)->handle($this->patron, $second, 'Erreur');
        $this->assertSame(DeviceStatus::EnStock, $this->phone->fresh()->status);
        $this->assertCannotCancel($first);
    }

    /** Donné en échange dans un SAV : « vendu » lui aussi, mais sans nouvelle ligne de vente. */
    public function test_refusee_si_l_appareil_a_ete_donne_en_echange(): void
    {
        $first = $this->paid();
        $this->buyAgain(Supplier::factory()->create());
        $other = $this->deviceIn($this->a);
        $sale = $this->sell(['imeis' => [$other->imei], 'warranty_days' => 30, 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $this->actAs($this->patron);
        $afterSale = app(OpenAfterSale::class)->handle($this->patron, $other->fresh(), 'Panne', (string) Str::uuid());
        app(ExchangeDevice::class)->handle($this->patron, $afterSale, $this->phone->imei, [], (string) Str::uuid());
        $this->assertSame(DeviceStatus::Vendu, $this->phone->fresh()->status);

        $this->assertCannotCancel($first);
    }
}
