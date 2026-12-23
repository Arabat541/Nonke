<?php

namespace Tests\Feature;

use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\ChangeDiscount;
use App\Actions\Sales\CollectSale;
use App\Actions\Sales\ReviewDiscount;
use App\Actions\TradeIns\ChangeTradeInPrice;
use App\Actions\TradeIns\RecordTradeIn;
use App\Enums\DeviceCondition;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\TradeIn;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTradeIns;
use Tests\TestCase;

/** Troc : enregistrement, plafond, validation, encaissement, abandon. */
class TradeInTest extends TestCase
{
    use BuildsTradeIns, RefreshDatabase;

    private const OLD = '356938035643809';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    private function phone(array $attributes = []): Device
    {
        return $this->deviceIn($this->a, $attributes + ['sale_price' => 150000, 'acquisition_cost' => 110000]);
    }

    /** Refus attendu sur $key, sans aucune écriture. */
    private function refused(string $key, callable $do): string
    {
        $count = fn () => [Sale::withoutGlobalScopes()->count(), TradeIn::withoutGlobalScopes()->count(),
            StockMovement::withoutGlobalScopes()->count(), CashMovement::withoutGlobalScopes()->count()];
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

    private function pending(int $final = 105001): Sale
    {
        $sale = $this->trade($this->phone(), ['final_price' => $final], ['payments' => []]);
        $this->assertSame(SaleStatus::EnAttente, $sale->status);

        return $sale;
    }

    // --- Troc payé ---------------------------------------------------------------------------------------

    public function test_troc_paye_sort_un_telephone_et_entre_l_ancien(): void
    {
        $phone = $this->phone();
        $sale = $this->trade($phone, [], ['payments' => [
            ['method' => 'especes', 'amount' => 30000],
            ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'W1', 'amount' => 20000],
        ]]);

        $this->assertSame([SaleStatus::Payee, 'ABG-V00001', 150000, 0, 50000], [$sale->status, $sale->number, $sale->total, $sale->discount, $sale->amountDue()]);
        $this->assertSame(DeviceStatus::Vendu, $phone->fresh()->status);
        $this->assertSame(40000, $sale->items()->sole()->margin());

        $old = $this->deviceByImei(self::OLD);
        $this->assertSame([$this->a->id, DeviceStatus::AReparer, DeviceOrigin::Troc, DeviceCondition::Occasion, 100000, 0, null, null, '64 Go'],
            [$old->shop_id, $old->status, $old->origin, $old->condition, $old->acquisition_cost, $old->repair_cost, $old->sale_price, $old->purchase_id, $old->storage]);
        $move = StockMovement::where('item_type', 'device')->where('item_id', $old->id)->sole();
        $this->assertSame([MovementType::Troc, 1, 100000, 'sale', $sale->id], [$move->type, $move->quantity, $move->unit_cost, $move->document_type, $move->document_id]);

        $trade = $sale->tradeIn;
        $this->assertSame([$old->id, 100000, $this->vendeurA->id, null], [$trade->device_id, $trade->final_price, $trade->declared_to, $trade->previous_status]);
        $this->assertCount(17, $trade->checks);
        $this->assertSame(['especes' => 30000, 'wave' => 20000], array_filter($this->drawer($this->a)));
        $this->assertSame(50000, $sale->netPaid());
        $this->assertPaymentsMatchCash();
    }

    public function test_complement_nul_sans_paiement(): void
    {
        $sale = $this->trade($this->phone(), ['starting_value' => 150000, 'suggested_price' => 150000, 'final_price' => 150000]);

        $this->assertSame([SaleStatus::Payee, 0], [$sale->status, $sale->amountDue()]);
        $this->assertSame(0, CashMovement::count());
        $this->assertNotNull($this->deviceByImei(self::OLD));
    }

    public function test_complement_negatif_refuse(): void
    {
        $message = $this->refused('trade.final_price', fn () => $this->trade($this->phone(),
            ['starting_value' => 160000, 'suggested_price' => 160000, 'final_price' => 150001], ['payments' => []]));
        $this->assertStringContainsString("ne rend pas d'argent", $message);
    }

    public function test_paiement_incomplet_refuse_jamais_a_credit(): void
    {
        $this->refused('payments', fn () => $this->trade($this->phone(), [], ['payments' => $this->cash(20000)]));
        $this->refused('payments', fn () => $this->trade($this->phone(), [], ['payments' => []]));
    }

    // --- Prix suggéré et plafond -------------------------------------------------------------------------

    public function test_plafond_au_franc_pres(): void
    {
        $this->assertSame(SaleStatus::Payee, $this->trade($this->phone(), ['final_price' => 105000])->status);
        $sale = $this->trade($this->phone(), ['final_price' => 105001, 'imei' => '490154203237518'], ['payments' => []]);
        $this->assertSame(SaleStatus::EnAttente, $sale->status);
        $this->assertSame(105, TradeIn::capFor(100));
        $this->assertSame(103, TradeIn::capFor(99)); // 4,95 F arrondis au franc inférieur
    }

    public function test_prix_suggere_a_zero_toute_reprise_attend(): void
    {
        $this->deductions(['fissures' => ['grave' => 200000]]);
        $answers = ['answers' => $this->answers(['fissures' => 'grave']), 'suggested_price' => 0];

        $this->assertSame(SaleStatus::Payee, $this->trade($this->phone(), $answers + ['final_price' => 0])->status);
        $this->assertSame(SaleStatus::EnAttente, $this->trade($this->phone(), $answers + ['final_price' => 1, 'imei' => '490154203237518'], ['payments' => []])->status);
    }

    public function test_droits_de_depasser_et_de_valider(): void
    {
        $this->vendeurA->revokePermissionTo('remises.accorder');
        $this->refused('trade.final_price', fn () => $this->trade($this->phone(), ['final_price' => 100001]));
        $this->assertSame(SaleStatus::Payee, $this->trade($this->phone(), ['final_price' => 90000])->status);

        // Le gérant valide son propre prix : payé tout de suite, et tracé.
        $sale = $this->trade($this->phone(), ['final_price' => 130000, 'imei' => '490154203237518'], [], $this->gerantA);
        $this->assertSame([SaleStatus::Payee, $this->gerantA->id], [$sale->status, $sale->validated_by]);
        $this->assertSame(['Prix de reprise au-dessus du prix suggéré', 'Prix de reprise validé'],
            Activity::withoutGlobalScopes()->where('log_name', 'vente')->orderBy('id')->pluck('description')->all());
    }

    public function test_deductions_changees(): void
    {
        $this->deductions(['fissures' => ['grave' => 15000]]);
        $answers = $this->answers(['fissures' => 'grave']);
        $message = $this->refused('trade.suggested_price', fn () => $this->trade($this->phone(), ['answers' => $answers, 'suggested_price' => 90000, 'final_price' => 90000]));
        $this->assertStringContainsString(fcfa(85000), $message);
    }

    public function test_deductions_copiees(): void
    {
        $this->deductions(['fissures' => ['grave' => 15000]]);
        $sale = $this->trade($this->phone(), ['answers' => $this->answers(['fissures' => 'grave']), 'suggested_price' => 85000, 'final_price' => 85000]);
        $this->deductions(['fissures' => ['grave' => 99000]]);

        $trade = $sale->fresh()->tradeIn;
        $this->assertSame([15000, 85000, 15000], [$trade->deductions, $trade->suggested_price, $trade->checks->firstWhere('point', 'fissures')->deduction]);
    }

    // --- Refus -------------------------------------------------------------------------------------------

    public function test_cas_bloquant_n_enregistre_rien(): void
    {
        $this->refused('trade.answers.compte_libere', fn () => $this->trade($this->phone(), ['answers' => $this->answers(['compte_libere' => 'non'])]));
        $this->refused('trade.answers.micro', fn () => $this->trade($this->phone(), ['answers' => $this->answers(['micro' => null])]));
    }

    public function test_champs_obligatoires(): void
    {
        $this->refused('trade.declared', fn () => $this->trade($this->phone(), ['declared' => false]));
        $this->refused('customer_id', fn () => $this->trade($this->phone(), [], ['customer_id' => null]));
        $this->refused('trade.phone_model_id', fn () => $this->trade($this->phone(), ['phone_model_id' => 999999]));
        $this->refused('trade.starting_value', fn () => $this->trade($this->phone(), ['starting_value' => 0]));
        $this->refused('trade.starting_value', fn () => $this->trade($this->phone(), ['starting_value' => '10.5']));
        $this->refused('trade.final_price', fn () => $this->trade($this->phone(), ['final_price' => ''], ['payments' => []]));
        $this->refused('trade.final_price', fn () => $this->trade($this->phone(), ['final_price' => -1]));
    }

    public function test_telephone_voulu_non_vendable(): void
    {
        // Créé avant toute connexion : un vendeur connecté écrit toujours dans sa boutique.
        $elsewhere = $this->deviceIn($this->b);
        $this->refused('imei', fn () => $this->trade($this->phone(['sale_price' => null]), [], ['payments' => []]));
        $this->refused('imei', fn () => $this->trade($this->phone(['status' => DeviceStatus::AReparer])));
        $this->refused('imei', fn () => $this->trade($elsewhere, [], ['shop_id' => $this->a->id]));
    }

    public function test_imei_repris_refuse(): void
    {
        // Créé avant toute connexion : un vendeur connecté écrit toujours dans sa boutique.
        $elsewhere = $this->deviceIn($this->b)->imei;
        $phone = $this->phone();
        $this->refused('trade.imei', fn () => $this->trade($phone, ['imei' => $phone->imei]));
        $this->refused('trade.imei', fn () => $this->trade($phone, ['imei' => '123']));

        $this->refused('trade.imei', fn () => $this->trade($phone, ['imei' => $this->phone()->imei]));
        // Ailleurs : le vendeur n'apprend pas où, le patron si.
        $this->assertStringNotContainsString('Beta', $this->refused('trade.imei', fn () => $this->trade($phone, ['imei' => $elsewhere])));
        $this->assertStringContainsString('Beta', $this->refused('trade.imei', fn () => $this->trade($phone, ['imei' => $elsewhere], [], $this->patron)));
    }

    public function test_telephone_vendu_repris_rouvre_sa_fiche(): void
    {
        // Créé avant toute connexion : un vendeur connecté écrit toujours dans sa boutique.
        $other = $this->deviceIn($this->b, ['status' => DeviceStatus::Vendu]);
        $sold = $this->phone();
        $this->sell(['imeis' => [$sold->imei], 'warranty_days' => 30, 'payments' => $this->cash(150000)]);
        $sale = $this->trade($this->phone(), ['imei' => $sold->imei]);

        $this->assertSame($sold->id, $sale->tradeIn->device_id);
        $this->assertSame(DeviceStatus::Vendu, $sale->tradeIn->previous_status);
        $this->assertSame([DeviceStatus::AReparer, 100000, null], [$sold->fresh()->status, $sold->fresh()->acquisition_cost, $sold->fresh()->sale_price]);

        // Vendu dans une autre boutique : la fiche change de boutique, sans garantie à rendre ici.
        $sale = $this->trade($this->phone(), ['imei' => $other->imei]);
        $this->assertNull($sale->tradeIn->previous_status);
        $this->assertSame($this->a->id, $this->deviceByImei($other->imei)->shop_id);
    }

    public function test_telephone_sous_sav_refuse(): void
    {
        $sold = $this->phone();
        $this->sell(['imeis' => [$sold->imei], 'warranty_days' => 30, 'payments' => $this->cash(150000)]);
        app(OpenAfterSale::class)->handle($this->vendeurA, $sold->fresh(), 'Écran noir', (string) Str::uuid());

        $this->assertStringContainsString('SAV', $this->refused('trade.imei', fn () => $this->trade($this->phone(), ['imei' => $sold->imei])));
    }

    // --- Attente, validation, encaissement ---------------------------------------------------------------

    public function test_attente_puis_acceptation_puis_encaissement(): void
    {
        $sale = $this->pending();
        $this->assertSame(DeviceStatus::Reserve, $sale->items()->sole()->item->status);
        $this->assertNull($this->deviceByImei(self::OLD));
        $this->assertNull($sale->number);

        $this->actAs($this->gerantA);
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, true);
        $this->assertSame(SaleStatus::AEncaisser, $sale->status);
        $this->assertNull($this->deviceByImei(self::OLD));
        $this->assertSame('Prix de reprise validé', Activity::withoutGlobalScopes()->latest('id')->first()->description);

        $this->actAs($this->vendeurA);
        $this->refused('payments', fn () => app(CollectSale::class)->handle($this->vendeurA, $sale, $this->cash(150000)));
        $sale = app(CollectSale::class)->handle($this->vendeurA, $sale, $this->cash(44999));
        $this->assertSame([SaleStatus::Payee, 'ABG-V00001'], [$sale->status, $sale->number]);
        $this->assertSame([DeviceStatus::AReparer, 105001], [$this->deviceByImei(self::OLD)->status, $this->deviceByImei(self::OLD)->acquisition_cost]);
        $this->assertSame(44999, $this->drawer($this->a)['especes']);
        $this->assertPaymentsMatchCash();
    }

    public function test_refus_nouveau_prix_encaissement(): void
    {
        $sale = $this->pending();
        $this->actAs($this->gerantA);
        $sale = app(ReviewDiscount::class)->handle($this->gerantA, $sale, false, 'Trop cher');
        $this->assertSame(SaleStatus::Refusee, $sale->status);

        $this->actAs($this->vendeurA);
        $action = app(ChangeTradeInPrice::class);
        foreach ([-1, 150001] as $bad) {
            $this->refused('final_price', fn () => $action->handle($this->vendeurA, $sale, $bad));
        }
        $sale = $action->handle($this->vendeurA, $sale, 106000);
        $this->assertSame([SaleStatus::EnAttente, null], [$sale->status, $sale->refusal_note]);
        $sale = $action->handle($this->vendeurA, $sale, 105000);
        $this->assertSame([SaleStatus::AEncaisser, 45000], [$sale->status, $sale->amountDue()]);
        $log = Activity::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame(['Prix de reprise modifié', 106000, 105000], [$log->description, $log->properties['trade_in_before'], $log->properties['trade_in_price']]);

        app(CollectSale::class)->handle($this->vendeurA, $sale, $this->cash(45000));
        $this->assertSame(105000, $this->deviceByImei(self::OLD)->acquisition_cost);
        $this->assertThrows(fn () => $action->handle($this->vendeurA, $sale->fresh(), 90000), AuthorizationException::class);
    }

    public function test_pas_de_remise_sur_un_troc(): void
    {
        $this->assertThrows(fn () => app(ChangeDiscount::class)->handle($this->vendeurA, $this->pending(), 1000), AuthorizationException::class);
    }

    public function test_abandon_laisse_le_telephone_au_client(): void
    {
        $sale = $this->pending();
        $sale = app(AbandonSale::class)->handle($this->vendeurA, $sale);

        $this->assertSame(SaleStatus::Abandonnee, $sale->status);
        $this->assertSame(DeviceStatus::EnStock, $sale->items()->sole()->item->status);
        $this->assertNull($this->deviceByImei(self::OLD));
    }

    public function test_meme_imei_dans_deux_trocs_en_attente(): void
    {
        [$first, $second] = [$this->pending(), $this->pending()];
        $this->actAs($this->gerantA);
        foreach ([$first, $second] as $sale) {
            app(ReviewDiscount::class)->handle($this->gerantA, $sale, true);
        }
        app(CollectSale::class)->handle($this->gerantA, $first->fresh(), $this->cash(44999));

        $this->refused('sale', fn () => app(CollectSale::class)->handle($this->gerantA, $second->fresh(), $this->cash(44999)));
        $this->assertSame(SaleStatus::AEncaisser, $second->fresh()->status);
        $this->assertSame(DeviceStatus::Reserve, $second->items()->sole()->item->status);
        $this->assertPaymentsMatchCash();
    }

    // --- Double envoi, cloisonnement ---------------------------------------------------------------------

    public function test_double_envoi(): void
    {
        $data = $this->tradeData($this->phone());
        $this->actAs($this->vendeurA);
        $first = app(RecordTradeIn::class)->handle($this->vendeurA, $data);
        $this->assertSame($first->id, app(RecordTradeIn::class)->handle($this->vendeurA, $data)->id);
        $this->assertSame([1, 1], [TradeIn::count(), CashMovement::count()]);

        $this->actAs($this->vendeurB);
        $this->assertThrows(fn () => app(RecordTradeIn::class)->handle($this->vendeurB, ['shop_id' => $this->b->id] + $data), AuthorizationException::class);
    }

    public function test_cloisonnement(): void
    {
        $phone = $this->phone();
        $sale = $this->pending();
        $this->actAs($this->vendeurB);
        $this->assertSame(0, TradeIn::count());
        foreach ([$this->vendeurB, $this->gerantB] as $user) {
            $this->assertFalse(RecordTradeIn::allowed($user, $this->a->id));
            $this->assertFalse(ChangeTradeInPrice::allowed($user, $sale));
            $this->assertThrows(fn () => app(RecordTradeIn::class)->handle($user, $this->tradeData($phone)), AuthorizationException::class);
        }
        $this->assertFalse(ReviewDiscount::allowed($this->gerantB, $sale));
        $without = User::factory()->vendeur($this->a)->create();
        $without->revokePermissionTo('ventes.vendre');
        $this->assertFalse(RecordTradeIn::allowed($without, $this->a->id));
    }
}
