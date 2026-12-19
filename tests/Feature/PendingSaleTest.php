<?php

namespace Tests\Feature;

use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\ChangeDiscount;
use App\Actions\Sales\CollectSale;
use App\Actions\Sales\ReviewDiscount;
use App\Actions\Stock\SetDevicePrice;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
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

class PendingSaleTest extends TestCase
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

    /** Vente en attente du vendeur A : 256 000 dont 20 000 de remise. */
    private function pending(int $discount = 20000): Sale
    {
        return $this->sell([
            'imeis' => [$this->phone->imei],
            'accessories' => [['product_id' => $this->cable->id, 'quantity' => 2]],
            'discount' => $discount,
        ]);
    }

    private function cash(int $amount): array
    {
        return [['method' => 'especes', 'amount' => $amount]];
    }

    private function movementCount(): int
    {
        return StockMovement::withoutGlobalScopes()->count();
    }

    public function test_le_gerant_de_la_boutique_accepte(): void
    {
        $sale = $this->pending();
        $this->assertSame(SaleStatus::EnAttente, $sale->status);

        $this->actAs($this->gerantA);
        $this->assertTrue(ReviewDiscount::allowed($this->gerantA, $sale));
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, true, null);

        $this->assertSame(SaleStatus::AEncaisser, $sale->status);
        $this->assertSame($this->gerantA->id, $sale->validated_by);
        $this->assertNotNull($sale->validated_at);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('description', 'Remise validée')->exists());
    }

    public function test_le_patron_accepte_a_distance(): void
    {
        $sale = $this->pending();
        $this->actAs($this->patron);

        $sale = app(ReviewDiscount::class)->handle($this->patron, $sale, true, null);

        $this->assertSame(SaleStatus::AEncaisser, $sale->status);
        $this->assertSame($this->patron->id, $sale->validated_by);
    }

    public function test_refus_avec_note(): void
    {
        $sale = $this->pending();
        $movements = $this->movementCount();
        $this->actAs($this->gerantA);

        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, false, 'Trop élevée');

        $this->assertSame(SaleStatus::Refusee, $sale->status);
        $this->assertSame('Trop élevée', $sale->refusal_note);
        $this->assertSame($this->gerantA->id, $sale->refused_by);
        $this->assertSame($movements, $this->movementCount());
        $this->assertSame(DeviceStatus::Reserve, $this->phone->fresh()->status);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('description', 'Remise refusée')->exists());
    }

    public function test_ni_le_vendeur_ni_le_gerant_d_une_autre_boutique_ne_valident(): void
    {
        $sale = $this->pending();

        foreach ([$this->vendeurA, $this->gerantB] as $user) {
            $this->actAs($user);
            $this->assertFalse(ReviewDiscount::allowed($user, $sale));
            try {
                app(ReviewDiscount::class)->handle($user, $sale, true, null);
                $this->fail('Validation non autorisée acceptée.');
            } catch (AuthorizationException) {
                $this->assertSame(SaleStatus::EnAttente, $sale->fresh()->status);
            }
        }
    }

    public function test_changer_la_remise_sous_le_plafond_rend_encaissable(): void
    {
        $sale = $this->pending();
        $this->actAs($this->gerantA);
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, false, null);

        $this->actAs($this->vendeurA);
        $sale = app(ChangeDiscount::class)->handle($this->vendeurA, $sale, 10000);

        $this->assertSame(SaleStatus::AEncaisser, $sale->status);
        $this->assertSame(10000, $sale->discount);
        $this->assertSame(246000, $sale->total);
        $this->assertNull($sale->refused_at);
        $this->assertNull($sale->refusal_note);
        $this->assertNull($sale->validated_by);
        $items = $sale->items()->get();
        $this->assertSame(10000, $items->sum('discount_share'));
        $this->assertSame(246000, $items->sum('line_total'));
        $log = Activity::withoutGlobalScopes()->where('description', 'Remise modifiée')->latest('id')->first();
        $this->assertSame(20000, $log->properties['before']);
        $this->assertSame(10000, $log->properties['after']);
    }

    public function test_changer_la_remise_au_dessus_repasse_en_attente(): void
    {
        $sale = $this->pending();

        $this->actAs($this->vendeurA);
        $sale = app(ChangeDiscount::class)->handle($this->vendeurA, $sale, 30000);

        $this->assertSame(SaleStatus::EnAttente, $sale->status);
        $this->assertSame(30000, $sale->discount);
        $this->assertNull($sale->validated_by);
        $this->assertNull($sale->validated_at);
        $this->assertSame(30000, (int) $sale->items()->sum('discount_share'));
    }

    public function test_changer_la_remise_au_dessus_par_le_gerant_valide_d_office(): void
    {
        $sale = $this->pending();
        $this->actAs($this->gerantA);
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, false, 'Trop élevée');
        $this->assertSame(SaleStatus::Refusee, $sale->status);

        $sale = app(ChangeDiscount::class)->handle($this->gerantA, $sale, 30000);

        $this->assertSame(SaleStatus::AEncaisser, $sale->status);
        $this->assertSame(30000, $sale->discount);
        $this->assertSame($this->gerantA->id, $sale->validated_by);
        $this->assertNotNull($sale->validated_at);
        $this->assertNull($sale->refused_at);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('log_name', 'vente')
            ->where('description', 'Remise validée')->where('subject_id', $sale->id)->exists());
    }

    public function test_changer_la_remise_refuse_un_montant_excessif(): void
    {
        $sale = $this->pending();
        $this->actAs($this->vendeurA);

        try {
            app(ChangeDiscount::class)->handle($this->vendeurA, $sale, 999999);
            $this->fail('Remise trop grande acceptée.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('discount', $e->errors);
        }
    }

    public function test_encaisser_apres_validation(): void
    {
        $sale = $this->pending();
        $this->actAs($this->gerantA);
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, true, null);
        $movements = $this->movementCount();

        $this->actAs($this->vendeurA);
        $this->assertTrue(CollectSale::allowed($this->vendeurA, $sale));
        $sale = app(CollectSale::class)->handle($this->vendeurA, $sale, $this->cash(236000));

        $this->assertSame(SaleStatus::Payee, $sale->status);
        $this->assertSame('ABG-V00001', $sale->number);
        $this->assertNotNull($sale->paid_at);
        $this->assertSame(DeviceStatus::Vendu, $this->phone->fresh()->status);
        $this->assertSame(1, Payment::withoutGlobalScopes()->where('sale_id', $sale->id)->count());
        $this->assertSame(236000, (int) Payment::withoutGlobalScopes()->where('sale_id', $sale->id)->sum('amount'));
        $this->assertSame($sale->total, $sale->netPaid());
        $this->assertSame($movements, $this->movementCount());
    }

    public function test_encaisser_avant_validation_refuse(): void
    {
        $sale = $this->pending();
        $this->actAs($this->vendeurA);

        $this->assertFalse(CollectSale::allowed($this->vendeurA, $sale));
        $this->expectException(AuthorizationException::class);
        app(CollectSale::class)->handle($this->vendeurA, $sale, $this->cash(236000));
    }

    public function test_encaisser_avec_un_mauvais_montant_refuse(): void
    {
        $sale = $this->pending();
        $this->actAs($this->gerantA);
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, true, null);

        $this->actAs($this->vendeurA);
        try {
            app(CollectSale::class)->handle($this->vendeurA, $sale, $this->cash(1000));
            $this->fail('Paiement incomplet accepté.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('payments', $e->errors);
        }
        $this->assertSame(SaleStatus::AEncaisser, $sale->fresh()->status);
        $this->assertNull($sale->fresh()->number);
    }

    public function test_encaisser_deux_fois_est_sans_effet(): void
    {
        $sale = $this->pending();
        $this->actAs($this->gerantA);
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, true, null);

        $this->actAs($this->vendeurA);
        $first = app(CollectSale::class)->handle($this->vendeurA, $sale, $this->cash(236000));
        $second = app(CollectSale::class)->handle($this->vendeurA, $sale->fresh(), $this->cash(236000));

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Payment::withoutGlobalScopes()->where('sale_id', $sale->id)->count());
        $this->assertSame('ABG-V00001', $second->number);
    }

    public function test_abandon_remet_le_stock_et_le_statut_precedent(): void
    {
        $sale = $this->pending();
        $this->assertSame(8, $this->cable->fresh()->quantity);
        $this->assertSame(DeviceStatus::Reserve, $this->phone->fresh()->status);

        $this->actAs($this->vendeurA);
        $this->assertTrue(AbandonSale::allowed($this->vendeurA, $sale));
        $sale = app(AbandonSale::class)->handle($this->vendeurA, $sale);

        $this->assertSame(SaleStatus::Abandonnee, $sale->status);
        $this->assertSame($this->vendeurA->id, $sale->abandoned_by);
        $this->assertSame(DeviceStatus::PretAVendre, $this->phone->fresh()->status);
        $this->assertSame(10, $this->cable->fresh()->quantity);
        $this->assertSame(2, StockMovement::withoutGlobalScopes()
            ->where('type', MovementType::Annulation)->where('reason', 'Vente abandonnée')
            ->where('document_id', $sale->id)->count());
        $this->assertTrue(Activity::withoutGlobalScopes()->where('description', 'Vente abandonnée')->exists());

        $back = StockMovement::withoutGlobalScopes()->where('type', MovementType::Annulation)->where('document_id', $sale->id)->get();
        $this->assertSame(1, $back->firstWhere('item_type', 'device')->quantity);
        $this->assertSame(2, $back->firstWhere('item_type', 'product')->quantity);
    }

    public function test_une_vente_abandonnee_ne_se_valide_ni_ne_s_encaisse(): void
    {
        $sale = $this->pending();
        $this->actAs($this->vendeurA);
        $sale = app(AbandonSale::class)->handle($this->vendeurA, $sale);

        $this->actAs($this->gerantA);
        $this->assertFalse(ReviewDiscount::allowed($this->gerantA, $sale));
        $this->assertFalse(CollectSale::allowed($this->gerantA, $sale));
        $this->assertFalse(AbandonSale::allowed($this->gerantA, $sale));
        $this->assertFalse(ChangeDiscount::allowed($this->gerantA, $sale));

        $this->expectException(AuthorizationException::class);
        app(CollectSale::class)->handle($this->gerantA, $sale, $this->cash(236000));
    }

    public function test_une_action_perimee_est_refusee_apres_le_verrou(): void
    {
        // L'objet en main dit « en attente », mais la vente a été abandonnée entre-temps.
        $stale = $this->pending();
        $this->actAs($this->vendeurA);
        app(AbandonSale::class)->handle($this->vendeurA, Sale::find($stale->id));

        $this->actAs($this->gerantA);
        try {
            app(ReviewDiscount::class)->handle($this->gerantA, $stale, true, null);
            $this->fail('Vente abandonnée validée.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('sale', $e->errors);
        }
        $this->assertSame(SaleStatus::Abandonnee, $stale->fresh()->status);
    }

    public function test_changement_de_prix_pendant_l_attente_sans_effet(): void
    {
        $sale = $this->pending();
        $this->actAs($this->patron);
        app(SetDevicePrice::class)->handle($this->patron, $this->phone->fresh(), 300000, false);
        $sale = app(ReviewDiscount::class)->handle($this->patron, $sale, true, null);

        $this->actAs($this->vendeurA);
        $sale = app(CollectSale::class)->handle($this->vendeurA, $sale, $this->cash(236000));

        $this->assertSame(236000, $sale->total);
        $this->assertSame(250000, $sale->items()->where('item_type', 'device')->first()->unit_price);
    }

    public function test_quantite_egale_somme_des_mouvements(): void
    {
        $sale = $this->pending();
        $this->actAs($this->vendeurA);
        $sale = app(AbandonSale::class)->handle($this->vendeurA, $sale);
        $this->assertQuantitiesMatchMovements();

        $second = $this->sell([
            'accessories' => [['product_id' => $this->cable->id, 'quantity' => 3]],
            'discount' => 5000,
        ]);
        $this->assertQuantitiesMatchMovements();
        $this->assertSame(7, $this->cable->fresh()->quantity);
        $this->assertSame(SaleStatus::EnAttente, $second->status);
    }
}
