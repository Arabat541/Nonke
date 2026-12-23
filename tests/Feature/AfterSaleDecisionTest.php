<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\FinishRepair;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\AfterSales\RefuseAfterSale;
use App\Actions\AfterSales\StartRepair;
use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\PaymentKind;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\AfterSale;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\Payment;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class AfterSaleDecisionTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->travelTo('2026-12-19 10:00:00');
    }

    /** Vente payée en boutique A (garantie 30 jours) d'un appareil à 250 000, et son SAV ouvert. */
    private function openedAfterSale(array $saleOverrides = [], ?Device $device = null): AfterSale
    {
        $device ??= $this->deviceIn($this->a);
        $this->sell($saleOverrides + [
            'warranty_days' => 30,
            'imeis' => [$device->imei],
            'payments' => [['method' => 'especes', 'amount' => 250000]],
        ]);

        return $this->open($device->fresh());
    }

    private function open(Device $device): AfterSale
    {
        $this->actAs($this->vendeurA);

        return app(OpenAfterSale::class)->handle($this->vendeurA, $device, 'Ne charge plus', (string) Str::uuid());
    }

    private function exchange(AfterSale $afterSale, string $imei, array $payments = [], ?User $actor = null): AfterSale
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(ExchangeDevice::class)->handle($actor, $afterSale, $imei, $payments, (string) Str::uuid());
    }

    private function refund(AfterSale $afterSale, CashPlace $place = CashPlace::Tiroir, CashBucket $bucket = CashBucket::Especes, ?User $actor = null): AfterSale
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(RefundAfterSale::class)->handle($actor, $afterSale, $place, $bucket, null);
    }

    private function assertRefused(callable $call, string $field, string $message): void
    {
        try {
            $call();
            $this->fail('Décision acceptée à tort.');
        } catch (StockRuleViolation $e) {
            $this->assertSame([$field => $message], $e->errors);
        }
    }

    private function savMovements(Device $device): array
    {
        return StockMovement::withoutGlobalScopes()->where('item_type', 'device')->where('item_id', $device->id)
            ->where('type', MovementType::Sav)->get()->all();
    }

    public function test_reparation_coût_sorti_de_la_caisse(): void
    {
        $afterSale = $this->openedAfterSale();
        $this->actAs($this->gerantA);

        $afterSale = app(StartRepair::class)->handle($this->gerantA, $afterSale, 'Connecteur à changer');
        $this->assertSame(AfterSaleStatus::EnReparation, $afterSale->status);
        $this->assertSame(AfterSaleDecision::Reparation, $afterSale->decision);
        $this->assertSame($this->gerantA->id, $afterSale->decided_by);

        $afterSale = app(FinishRepair::class)->handle($this->gerantA, $afterSale, 15000, CashPlace::Tiroir, CashBucket::Especes, null);

        $this->assertSame(AfterSaleStatus::Termine, $afterSale->status);
        $this->assertSame(15000, $afterSale->repair_cost);
        $this->assertSame($this->gerantA->id, $afterSale->closed_by);
        $line = CashMovement::withoutGlobalScopes()->where('type', CashMovementType::ReparationSav)->sole();
        $this->assertSame(-15000, $line->amount);
        $this->assertSame(CashPlace::Tiroir, $line->place);
        $this->assertSame("SAV n° {$afterSale->number} – réparation", $line->reason);
        $this->assertTrue($line->source->is($afterSale));
        $this->assertSame(250000 - 15000, $this->drawer($this->a)['especes']);
        $this->assertSame(DeviceStatus::Vendu, $afterSale->device->fresh()->status);
        $this->assertSame([], $this->savMovements($afterSale->device));

        // Coût 0 : aucune ligne de caisse.
        $second = $this->openedAfterSale();
        $this->actAs($this->gerantA);
        app(StartRepair::class)->handle($this->gerantA, $second, null);
        $second = app(FinishRepair::class)->handle($this->gerantA, $second, 0, null, null, null);
        $this->assertSame(AfterSaleStatus::Termine, $second->status);
        $this->assertSame(0, $second->repair_cost);
        $this->assertSame(1, CashMovement::withoutGlobalScopes()->where('type', CashMovementType::ReparationSav)->count());

        $this->assertSame(['Réparation lancée', 'Réparation terminée'], Activity::withoutGlobalScopes()->where('log_name', 'sav')
            ->where('subject_id', $afterSale->id)->where('description', '!=', 'SAV ouvert')->orderBy('id')->pluck('description')->all());
    }

    public function test_reparation_coût_negatif_ou_poche_vide_refuse(): void
    {
        $afterSale = $this->openedAfterSale();
        $this->actAs($this->gerantA);
        app(StartRepair::class)->handle($this->gerantA, $afterSale, null);

        $this->assertRefused(fn () => app(FinishRepair::class)->handle($this->gerantA, $afterSale, -1, CashPlace::Tiroir, CashBucket::Especes, null),
            'repair_cost', 'Le coût doit être un nombre entier de FCFA, 0 ou plus.');
        $this->assertRefused(fn () => app(FinishRepair::class)->handle($this->gerantA, $afterSale, 15000, null, null, null),
            'place', 'Choisissez où prendre l\'argent de la réparation.');
        $this->assertRefused(fn () => app(FinishRepair::class)->handle($this->gerantA, $afterSale, 15000, CashPlace::Tiroir, CashBucket::Orange, null),
            'reference', 'La référence de la transaction est obligatoire en mobile money.');
        $this->assertRefused(fn () => app(FinishRepair::class)->handle($this->gerantA, $afterSale, 15000, CashPlace::Tiroir, CashBucket::Orange, 'OM-1'),
            'amount', "Il n'y a que ".fcfa(0)." en Orange Money dans le tiroir. Prenez-les dans le coffre ou passez de l'argent du coffre au tiroir.");
        $this->assertSame(AfterSaleStatus::EnReparation, $afterSale->fresh()->status);
    }

    public function test_echange_meme_prix_sans_complement(): void
    {
        $afterSale = $this->openedAfterSale();
        $returned = $afterSale->device;
        $replacement = $this->deviceIn($this->a, ['sale_price' => 250000, 'acquisition_cost' => 190000, 'repair_cost' => 5000]);

        $afterSale = $this->exchange($afterSale, $replacement->imei);

        $this->assertSame(AfterSaleStatus::Termine, $afterSale->status);
        $this->assertSame(AfterSaleDecision::Echange, $afterSale->decision);
        $this->assertSame($replacement->id, $afterSale->replacement_device_id);
        $this->assertSame(250000, $afterSale->replacement_price);
        $this->assertSame(195000, $afterSale->replacement_cost);
        $this->assertSame(0, $afterSale->complement);
        $this->assertSame(0, Payment::withoutGlobalScopes()->whereNotNull('after_sale_id')->count());
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->where('type', CashMovementType::ComplementSav)->count());

        $this->assertSame(DeviceStatus::Vendu, $replacement->fresh()->status);
        $out = $this->savMovements($replacement);
        $this->assertCount(1, $out);
        $this->assertSame(-1, $out[0]->quantity);
        $this->assertSame(195000, $out[0]->unit_cost);
        $this->assertSame('after_sale', $out[0]->document_type);
        $this->assertSame($afterSale->id, $out[0]->document_id);
        $this->assertSame($this->gerantA->id, $out[0]->user_id);

        $this->assertSame(DeviceStatus::AReparer, $returned->fresh()->status);
        $item = $afterSale->saleItem->fresh();
        $this->assertNotNull($item->returned_at);
        $this->assertSame($afterSale->id, $item->after_sale_id);

        $this->assertSame('Appareil échangé', Activity::withoutGlobalScopes()->where('log_name', 'sav')->latest('id')->first()->description);
    }

    public function test_echange_plus_cher_avec_complement(): void
    {
        $afterSale = $this->openedAfterSale();
        $replacement = $this->deviceIn($this->a, ['sale_price' => 280000]);

        $this->assertRefused(fn () => $this->exchange($afterSale, $replacement->imei, [['method' => 'especes', 'amount' => 20000]]),
            'payments', 'Les paiements (20 000 FCFA) doivent faire exactement le total (30 000 FCFA).');

        $afterSale = $this->exchange($afterSale, $replacement->imei, [
            ['method' => 'especes', 'amount' => 10000],
            ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'WV-77', 'amount' => 20000],
        ]);

        $this->assertSame(30000, $afterSale->complement);
        $payments = Payment::withoutGlobalScopes()->where('after_sale_id', $afterSale->id)->orderBy('id')->get();
        $this->assertCount(2, $payments);
        $this->assertSame([10000, 20000], $payments->pluck('amount')->all());
        foreach ($payments as $payment) {
            $this->assertSame(PaymentKind::Encaissement, $payment->kind);
            $this->assertNull($payment->sale_id);
        }
        $lines = CashMovement::withoutGlobalScopes()->where('type', CashMovementType::ComplementSav)->orderBy('id')->get();
        $this->assertSame([10000, 20000], $lines->pluck('amount')->all());
        $this->assertSame([CashPlace::Tiroir, CashPlace::Tiroir], $lines->pluck('place')->all());
        $this->assertSame(260000, $this->drawer($this->a)['especes']);
        $this->assertSame(20000, $this->drawer($this->a)['wave']);
        // Le complément, payé sur le SAV, compte dans le net payé de la vente.
        $this->assertSame(280000, $afterSale->sale->netPaid());
    }

    public function test_echange_moins_cher_refuse(): void
    {
        $afterSale = $this->openedAfterSale();
        $cheaper = $this->deviceIn($this->a, ['sale_price' => 249999]);

        $this->assertRefused(fn () => $this->exchange($afterSale, $cheaper->imei), 'imei',
            'Le remplaçant doit coûter au moins '.fcfa(250000).'. Sinon, remboursez le client.');
        $this->assertSame(AfterSaleStatus::Ouvert, $afterSale->fresh()->status);
        $this->assertSame(DeviceStatus::EnStock, $cheaper->fresh()->status);
        $this->assertSame(DeviceStatus::Vendu, $afterSale->device->fresh()->status);
    }

    public function test_remplacant_non_vendable_ou_autre_boutique_refuse_sans_fuite(): void
    {
        $afterSale = $this->openedAfterSale();
        $this->actAs($this->patron);
        $elsewhere = $this->deviceIn($this->b);
        $this->assertSame($this->b->id, $elsewhere->shop_id);
        $broken = $this->deviceIn($this->a, ['status' => DeviceStatus::AReparer]);

        $this->assertRefused(fn () => $this->exchange($afterSale, $elsewhere->imei), 'imei', 'IMEI introuvable dans le stock de cette boutique.');
        $this->assertRefused(fn () => $this->exchange($afterSale, $broken->imei), 'imei', 'Cet appareil est « À réparer » : il ne peut pas servir de remplaçant.');
        $this->assertRefused(fn () => $this->exchange($afterSale, $afterSale->device->imei), 'imei', 'Cet appareil est « Vendu » : il ne peut pas servir de remplaçant.');
        $this->assertRefused(fn () => $this->exchange($afterSale, '12345'), 'imei', "L'IMEI doit compter 15 chiffres.");
        $this->assertSame(AfterSaleStatus::Ouvert, $afterSale->fresh()->status);
        $this->assertSame(DeviceStatus::EnStock, $elsewhere->fresh()->status);
    }

    public function test_remplacant_sans_prix_refuse(): void
    {
        $afterSale = $this->openedAfterSale();
        $noPrice = $this->deviceIn($this->a, ['sale_price' => null]);

        $this->assertRefused(fn () => $this->exchange($afterSale, $noPrice->imei), 'imei', $noPrice->isNew()
            ? 'Prix à enregistrer par le patron avant l\'échange.'
            : 'Prix de vente à enregistrer avant l\'échange.');
    }

    public function test_la_remise_d_origine_n_est_pas_reprise(): void
    {
        $afterSale = $this->openedAfterSale([
            'discount' => 10000,
            'payments' => [['method' => 'especes', 'amount' => 240000]],
        ]);
        $this->assertSame(250000, $afterSale->saleItem->unit_price);
        $this->assertSame(240000, $afterSale->saleItem->line_total);
        $replacement = $this->deviceIn($this->a, ['sale_price' => 250000]);

        $afterSale = $this->exchange($afterSale, $replacement->imei);

        $this->assertSame(0, $afterSale->complement);
    }

    public function test_appareil_retourne_a_reparer_occasion_sans_prix(): void
    {
        $device = $this->deviceIn($this->a, ['condition' => DeviceCondition::Neuf, 'acquisition_cost' => 200000, 'repair_cost' => 3000]);
        $afterSale = $this->openedAfterSale([], $device);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 1);

        $this->refund($afterSale);

        $device->refresh();
        $this->assertSame(DeviceStatus::AReparer, $device->status);
        $this->assertSame(DeviceCondition::Occasion, $device->condition);
        $this->assertNull($device->sale_price);
        $this->assertSame(203000, $device->costPrice());
        $back = $this->savMovements($device);
        $this->assertCount(1, $back);
        $this->assertSame(1, $back[0]->quantity);
        $this->assertSame(203000, $back[0]->unit_cost);
        $this->assertSame("Retour SAV n° {$afterSale->number}", $back[0]->reason);
        $this->assertSame('after_sale', $back[0]->document_type);
        // Entrée, vente, retour : l'appareil est compté une fois en stock.
        $this->assertSame(0, (int) StockMovement::withoutGlobalScopes()->where('item_type', 'device')->where('item_id', $device->id)
            ->whereIn('type', [MovementType::Vente, MovementType::Sav])->sum('quantity'));
        $this->assertQuantitiesMatchMovements();
        // Le prix effacé ne passe pas pour un changement de prix manuel : il est dans le journal du SAV.
        $this->assertSame(0, Activity::withoutGlobalScopes()->where('log_name', 'prix')->count());
        $log = Activity::withoutGlobalScopes()->where('log_name', 'sav')->latest('id')->first();
        $this->assertSame(250000, $log->properties['returned']['sale_price_before']);
        $this->assertSame('vendu', $log->properties['returned']['status_before']);
        $this->assertSame('a_reparer', $log->properties['returned']['status_after']);
    }

    public function test_remboursement_egal_a_la_ligne_apres_remise(): void
    {
        $device = $this->deviceIn($this->a);
        $product = $this->productIn($this->a, price: 50000);
        $sale = $this->sell([
            'warranty_days' => 30,
            'discount' => 30000,
            'imeis' => [$device->imei],
            'accessories' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => 'especes', 'amount' => 270000]],
        ], $this->gerantA);
        $item = $sale->items()->where('item_type', 'device')->sole();
        $this->assertSame(250000 - $item->discount_share, $item->line_total);
        $this->assertGreaterThan(0, $item->discount_share);
        $afterSale = $this->open($device->fresh());

        $afterSale = $this->refund($afterSale);

        $this->assertSame(AfterSaleDecision::Remboursement, $afterSale->decision);
        $this->assertSame($item->line_total, $afterSale->refund_amount);
        $payment = Payment::withoutGlobalScopes()->where('after_sale_id', $afterSale->id)->sole();
        $this->assertSame(PaymentKind::Remboursement, $payment->kind);
        $this->assertSame($sale->id, $payment->sale_id);
        $this->assertSame($item->line_total, $payment->amount);
        $line = CashMovement::withoutGlobalScopes()->where('source_type', 'payment')->where('source_id', $payment->id)->sole();
        $this->assertSame(CashMovementType::Remboursement, $line->type);
        $this->assertSame(-$item->line_total, $line->amount);
        $this->assertSame(270000 - $item->line_total, $sale->fresh()->netPaid());
        $this->assertSame(270000 - $item->line_total, $this->drawer($this->a)['especes']);
        $this->assertNotNull($item->fresh()->returned_at);
        $this->assertSame($afterSale->id, $item->fresh()->after_sale_id);
        $this->assertNull($sale->items()->where('item_type', 'product')->sole()->returned_at);
        $this->assertSame(9, $product->fresh()->quantity);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_remboursement_a_zero_sans_paiement_ni_caisse(): void
    {
        $device = $this->deviceIn($this->a);
        $sale = $this->sell(['warranty_days' => 30, 'discount' => 250000, 'imeis' => [$device->imei], 'payments' => []], $this->gerantA);
        $item = $sale->items()->sole();
        $this->assertSame(0, $item->line_total);
        $afterSale = $this->open($device->fresh());

        $afterSale = $this->refund($afterSale, CashPlace::Tiroir, CashBucket::Especes);

        $this->assertSame(AfterSaleStatus::Termine, $afterSale->status);
        $this->assertSame(AfterSaleDecision::Remboursement, $afterSale->decision);
        $this->assertSame(0, $afterSale->refund_amount);
        $this->assertSame(0, Payment::withoutGlobalScopes()->where('after_sale_id', $afterSale->id)->count());
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->where('type', CashMovementType::Remboursement)->count());
        $this->assertSame(DeviceStatus::AReparer, $device->fresh()->status);
        $this->assertCount(1, $this->savMovements($device));
        $this->assertNotNull($item->fresh()->returned_at);
    }

    public function test_remboursement_refuse_si_la_poche_est_vide(): void
    {
        // Vente payée en Wave : le tiroir n'a pas d'espèces.
        $afterSale = $this->openedAfterSale([
            'payments' => [['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'WV-1', 'amount' => 250000]],
        ]);

        $this->assertRefused(fn () => $this->refund($afterSale), 'amount',
            "Il n'y a que ".fcfa(0)." en espèces dans le tiroir. Prenez-les dans le coffre ou passez de l'argent du coffre au tiroir.");
        $this->assertSame(AfterSaleStatus::Ouvert, $afterSale->fresh()->status);
        $this->assertSame(DeviceStatus::Vendu, $afterSale->device->fresh()->status);
        $this->assertSame(0, Payment::withoutGlobalScopes()->whereNotNull('after_sale_id')->count());

        // Un vendeur avec sav.valider mais sans caisse.coffre ne touche pas au coffre.
        $this->vendeurA->givePermissionTo('sav.valider');
        $this->assertFalse(RefundAfterSale::allowed($this->vendeurA, $afterSale, CashPlace::Coffre));
        $this->assertTrue(RefundAfterSale::allowed($this->vendeurA, $afterSale, CashPlace::Tiroir));
        $this->expectsAuthorization(fn () => $this->refund($afterSale, CashPlace::Coffre, actor: $this->vendeurA));

        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 300000);
        $afterSale = $this->refund($afterSale, CashPlace::Coffre);

        $this->assertSame(AfterSaleStatus::Termine, $afterSale->status);
        $this->assertSame(50000, $this->safe($this->a)['especes']);
        $this->assertSame(250000, $this->drawer($this->a)['wave']);
    }

    public function test_remboursement_mobile_money_exige_une_reference(): void
    {
        $afterSale = $this->openedAfterSale([
            'payments' => [['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'WV-1', 'amount' => 250000]],
        ]);
        $this->actAs($this->gerantA);

        $this->assertRefused(fn () => app(RefundAfterSale::class)->handle($this->gerantA, $afterSale, CashPlace::Tiroir, CashBucket::Wave, ' '),
            'reference', 'La référence de la transaction est obligatoire en mobile money.');

        app(RefundAfterSale::class)->handle($this->gerantA, $afterSale, CashPlace::Tiroir, CashBucket::Wave, 'WV-R1');
        $payment = Payment::withoutGlobalScopes()->where('after_sale_id', $afterSale->id)->sole();
        $this->assertSame('WV-R1', $payment->reference);
        $this->assertSame(0, $this->drawer($this->a)['wave']);
    }

    public function test_sav_sur_un_remplacant_rattache_au_sav_d_origine(): void
    {
        $first = $this->openedAfterSale();
        $replacement = $this->deviceIn($this->a, ['sale_price' => 280000]);
        $first = $this->exchange($first, $replacement->imei, [['method' => 'especes', 'amount' => 30000]]);
        $this->travel(5)->days();

        $second = $this->open($replacement->fresh());

        $this->assertSame($first->id, $second->previous_after_sale_id);
        $this->assertSame($first->sale_id, $second->sale_id);
        $this->assertSame($first->sale_item_id, $second->sale_item_id);
        $this->assertSame($replacement->id, $second->device_id);
        $this->assertSame($first->warrantyEndsAt()->toDateString(), $second->warrantyEndsAt()->toDateString());
        $this->assertSame(280000, $second->refundableAmount());

        // Second échange : le plancher est le prix du remplaçant (prix d'origine + compléments déjà payés).
        $other = $this->deviceIn($this->a, ['sale_price' => 279999]);
        $this->assertRefused(fn () => $this->exchange($second, $other->imei), 'imei',
            'Le remplaçant doit coûter au moins '.fcfa(280000).'. Sinon, remboursez le client.');
        $third = $this->deviceIn($this->a, ['sale_price' => 300000]);
        $second = $this->exchange($second, $third->imei, [['method' => 'especes', 'amount' => 20000]]);
        $this->assertSame(20000, $second->complement);
        // La ligne de vente reste rattachée au premier SAV.
        $this->assertSame($first->id, $second->saleItem->fresh()->after_sale_id);

        $thirdSav = $this->open($third->fresh());
        $this->assertSame($second->id, $thirdSav->previous_after_sale_id);
        $this->assertSame(300000, $thirdSav->refundableAmount());
    }

    public function test_remboursement_d_un_remplacant_inclut_les_complements(): void
    {
        $first = $this->openedAfterSale([
            'discount' => 10000,
            'payments' => [['method' => 'especes', 'amount' => 240000]],
        ]);
        $replacement = $this->deviceIn($this->a, ['sale_price' => 280000]);
        $this->exchange($first, $replacement->imei, [['method' => 'especes', 'amount' => 30000]]);
        $second = $this->open($replacement->fresh());

        $second = $this->refund($second);

        // Payé pour l'appareil d'origine (240 000, remise déduite) + complément (30 000).
        $this->assertSame(270000, $second->refund_amount);
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->assertSame(DeviceStatus::AReparer, $replacement->fresh()->status);
        $this->assertSame(DeviceStatus::AReparer, $first->device->fresh()->status);
        $this->assertSame($first->id, $first->saleItem->fresh()->after_sale_id);
    }

    public function test_refus_note_obligatoire(): void
    {
        $afterSale = $this->openedAfterSale();
        $this->actAs($this->gerantA);

        $this->assertRefused(fn () => app(RefuseAfterSale::class)->handle($this->gerantA, $afterSale, '  '),
            'decision_note', 'Expliquez pourquoi le SAV est refusé.');

        $afterSale = app(RefuseAfterSale::class)->handle($this->gerantA, $afterSale, 'Écran cassé : chute, hors garantie');

        $this->assertSame(AfterSaleStatus::Refuse, $afterSale->status);
        $this->assertSame(AfterSaleDecision::Refus, $afterSale->decision);
        $this->assertSame('Écran cassé : chute, hors garantie', $afterSale->decision_note);
        $this->assertSame(DeviceStatus::Vendu, $afterSale->device->fresh()->status);
        $this->assertSame(0, CashMovement::withoutGlobalScopes()->where('type', '!=', CashMovementType::Vente)->count());
        $this->assertSame('SAV refusé', Activity::withoutGlobalScopes()->where('log_name', 'sav')->latest('id')->first()->description);
    }

    public function test_vendeur_ne_decide_pas(): void
    {
        $afterSale = $this->openedAfterSale();
        $replacement = $this->deviceIn($this->a);

        $this->assertFalse(StartRepair::allowed($this->vendeurA, $afterSale));
        $this->assertFalse(ExchangeDevice::allowed($this->vendeurA, $afterSale));
        $this->assertFalse(RefundAfterSale::allowed($this->vendeurA, $afterSale));
        $this->assertFalse(RefuseAfterSale::allowed($this->vendeurA, $afterSale));
        $this->assertTrue(StartRepair::allowed($this->gerantA, $afterSale));
        $this->assertTrue(StartRepair::allowed($this->patron, $afterSale));

        $this->expectsAuthorization(fn () => $this->exchange($afterSale, $replacement->imei, actor: $this->vendeurA));
        $this->expectsAuthorization(fn () => $this->refund($afterSale, actor: $this->vendeurA));
        $this->actAs($this->vendeurA);
        $this->expectsAuthorization(fn () => app(StartRepair::class)->handle($this->vendeurA, $afterSale, null));
        $this->expectsAuthorization(fn () => app(RefuseAfterSale::class)->handle($this->vendeurA, $afterSale, 'Non'));
        $this->assertSame(AfterSaleStatus::Ouvert, $afterSale->fresh()->status);
    }

    public function test_gerant_de_b_ne_decide_pas(): void
    {
        $afterSale = $this->openedAfterSale();
        $replacement = $this->deviceIn($this->a);

        $this->assertFalse(StartRepair::allowed($this->gerantB, $afterSale));
        $this->assertFalse(RefundAfterSale::allowed($this->gerantB, $afterSale));
        $this->expectsAuthorization(fn () => $this->exchange($afterSale, $replacement->imei, actor: $this->gerantB));
        $this->expectsAuthorization(fn () => $this->refund($afterSale, actor: $this->gerantB));
        $this->assertSame(AfterSaleStatus::Ouvert, $afterSale->fresh()->status);

        // Le patron décide partout.
        $this->exchange($afterSale, $replacement->imei, actor: $this->patron);
        $this->assertSame(AfterSaleStatus::Termine, $afterSale->fresh()->status);
    }

    public function test_decision_deux_fois_est_sans_effet(): void
    {
        $afterSale = $this->openedAfterSale();
        $replacement = $this->deviceIn($this->a, ['sale_price' => 280000]);
        $other = $this->deviceIn($this->a, ['sale_price' => 280000]);
        $stale = $afterSale->fresh();

        $this->exchange($afterSale, $replacement->imei, [['method' => 'especes', 'amount' => 30000]]);
        $counts = fn () => [
            Payment::withoutGlobalScopes()->count(), CashMovement::withoutGlobalScopes()->count(),
            StockMovement::withoutGlobalScopes()->count(), Activity::withoutGlobalScopes()->where('log_name', 'sav')->count(),
        ];
        $before = $counts();

        // Double tap avec l'objet périmé (statut encore « ouvert » en mémoire) : relu sous verrou.
        $this->assertRefused(fn () => $this->exchange($stale, $other->imei, [['method' => 'especes', 'amount' => 30000]]),
            'after_sale', 'Ce SAV est déjà traité.');
        $this->assertRefused(fn () => $this->refund($stale), 'after_sale', 'Ce SAV est déjà traité.');
        $this->actAs($this->gerantA);
        $this->assertRefused(fn () => app(StartRepair::class)->handle($this->gerantA, $stale, null), 'after_sale', 'Ce SAV est déjà traité.');
        $this->assertRefused(fn () => app(RefuseAfterSale::class)->handle($this->gerantA, $stale, 'Non'), 'after_sale', 'Ce SAV est déjà traité.');
        $this->assertRefused(fn () => app(FinishRepair::class)->handle($this->gerantA, $stale, 0, null, null, null), 'after_sale', 'Ce SAV est déjà traité.');

        $this->assertSame($before, $counts());
        $this->assertSame(DeviceStatus::EnStock, $other->fresh()->status);
        $this->assertSame(30000, $afterSale->fresh()->complement);

        // allowed() tient compte du statut.
        $this->assertFalse(ExchangeDevice::allowed($this->gerantA, $afterSale->fresh()));
        $this->assertFalse(FinishRepair::allowed($this->gerantA, $afterSale->fresh()));
    }

    private function expectsAuthorization(callable $call): void
    {
        try {
            $call();
            $this->fail('Action autorisée à tort.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }
}
