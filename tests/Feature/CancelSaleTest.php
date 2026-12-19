<?php

namespace Tests\Feature;

use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\CancelSale;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsSales;
use Tests\TestCase;

class CancelSaleTest extends TestCase
{
    use BuildsSales, RefreshDatabase;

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
}
