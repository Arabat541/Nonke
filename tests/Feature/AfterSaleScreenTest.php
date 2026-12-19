<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\PaymentKind;
use App\Models\Activity;
use App\Models\AfterSale;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Support\ActivityPresenter;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class AfterSaleScreenTest extends TestCase
{
    use BuildsCash {
        deviceIn as private baseDeviceIn;
    }
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->travelTo('2026-12-19 10:00:00');
    }

    /** Le stock est créé par le patron : un vendeur connecté ne peut pas écrire dans une autre boutique. */
    protected function deviceIn(Shop $shop, array $attributes = []): Device
    {
        $this->actAs($this->patron);

        return $this->baseDeviceIn($shop, $attributes);
    }

    /** Appareil à 250 000 vendu en boutique A, garantie 30 jours, payé en espèces. */
    private function soldDevice(int $warranty = 30): Device
    {
        $device = $this->deviceIn($this->a);
        $this->sell(['warranty_days' => $warranty, 'imeis' => [$device->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);

        return $device->fresh();
    }

    private function saleOf(Device $device): Sale
    {
        return SaleItem::where('item_type', 'device')->where('item_id', $device->id)->sole()->sale;
    }

    private function openedAfterSale(?Device $device = null): AfterSale
    {
        $device ??= $this->soldDevice();
        $this->actAs($this->vendeurA);

        return app(OpenAfterSale::class)->handle($this->vendeurA, $device, 'Ne charge plus', (string) Str::uuid());
    }

    /** Échange contre un appareil à 280 000 (complément 30 000 en espèces). */
    private function exchanged(): array
    {
        $afterSale = $this->openedAfterSale();
        $replacement = $this->deviceIn($this->a, ['sale_price' => 280000, 'acquisition_cost' => 211111]);
        $this->actAs($this->gerantA);
        $afterSale = app(ExchangeDevice::class)->handle($this->gerantA, $afterSale, $replacement->imei,
            [['method' => 'especes', 'amount' => 30000]], (string) Str::uuid());

        return [$afterSale, $replacement];
    }

    public function test_parcours_http_ouverture_puis_remboursement(): void
    {
        $device = $this->soldDevice();

        $this->actAs($this->vendeurA);
        $this->get(route('sav.create', ['imei' => $device->imei]))->assertOk()
            ->assertSee('value="'.$device->imei.'"', false)
            ->assertSee('name="idempotency_key"', false);

        // Motif manquant ou trop long : erreur sur le champ.
        $this->post(route('sav.store'), ['imei' => $device->imei, 'reason' => '', 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('reason');
        $this->post(route('sav.store'), ['imei' => $device->imei, 'reason' => str_repeat('a', 501), 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('reason');
        $this->assertSame(0, AfterSale::count());

        $key = (string) Str::uuid();
        $response = $this->post(route('sav.store'), ['imei' => $device->imei, 'reason' => 'Écran qui clignote', 'idempotency_key' => $key]);
        $afterSale = AfterSale::sole();
        $response->assertRedirect(route('sav.show', $afterSale))->assertSessionHas('status');
        $this->assertSame('ABG-S0001', $afterSale->number);

        // Second envoi du même formulaire : on montre le SAV, sans erreur ni doublon.
        $this->post(route('sav.store'), ['imei' => $device->imei, 'reason' => 'Écran qui clignote', 'idempotency_key' => $key])
            ->assertRedirect(route('sav.show', $afterSale))->assertSessionHas('warning', 'Ce SAV est déjà traité.');
        $this->assertSame(1, AfterSale::count());

        $this->get(route('sav.index'))->assertOk()->assertSee('ABG-S0001');
        $this->get(route('sav.show', $afterSale))->assertOk()->assertSee('Écran qui clignote')->assertDontSee('Rembourser');
        $this->post(route('sav.refund', $afterSale), ['place' => 'tiroir', 'bucket' => 'especes'])->assertForbidden();

        $this->actAs($this->gerantA);
        $this->get(route('sav.show', $afterSale))->assertOk()->assertSee('Rembourser')->assertSee(fcfa(250000));
        $this->post(route('sav.refund', $afterSale), ['place' => 'tiroir', 'bucket' => 'especes'])
            ->assertRedirect(route('sav.show', $afterSale))->assertSessionHas('status');

        $afterSale->refresh();
        $this->assertSame(AfterSaleStatus::Termine, $afterSale->status);
        $this->assertSame(AfterSaleDecision::Remboursement, $afterSale->decision);
        $this->assertSame(250000, $afterSale->refund_amount);
        $this->assertSame(0, $this->drawer($this->a)['especes']);

        // Double appui sur « Rembourser » : une seule écriture.
        $this->post(route('sav.refund', $afterSale), ['place' => 'tiroir', 'bucket' => 'especes'])
            ->assertRedirect(route('sav.show', $afterSale))->assertSessionHas('warning', 'Ce SAV est déjà traité.');
        $this->assertSame(1, Payment::where('kind', PaymentKind::Remboursement)->count());

        $this->get(route('sav.show', $afterSale))->assertOk()->assertSee(route('sav.ticket', $afterSale));
        $this->get(route('sav.ticket', $afterSale))->assertOk()
            ->assertSee('Remboursement')->assertSee(fcfa(250000))->assertSee('Espèces')->assertSee($device->imei);
        $this->get(route('sav.index', ['statut' => 'ouvert']))->assertOk()->assertDontSee('ABG-S0001');
        $this->get(route('sav.index', ['statut' => 'termine']))->assertOk()->assertSee('ABG-S0001');
    }

    public function test_decisions_http_reparation_et_refus(): void
    {
        $afterSale = $this->openedAfterSale();
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 50000);

        $this->actAs($this->gerantA);
        $this->post(route('sav.repair.start', $afterSale), ['note' => 'Connecteur'])->assertRedirect(route('sav.show', $afterSale));
        $this->post(route('sav.repair.start', $afterSale), ['note' => 'Connecteur'])
            ->assertSessionHas('warning', 'Ce SAV est déjà traité.');
        $this->assertSame(AfterSaleStatus::EnReparation, $afterSale->fresh()->status);

        $this->post(route('sav.repair.finish', $afterSale), ['repair_cost' => '12.5'])->assertSessionHasErrors('repair_cost');
        $this->post(route('sav.repair.finish', $afterSale), ['repair_cost' => 15000, 'place' => 'coffre', 'bucket' => 'especes'])
            ->assertRedirect(route('sav.show', $afterSale));
        $this->assertSame(15000, $afterSale->fresh()->repair_cost);
        $this->assertSame(35000, $this->safe($this->a)['especes']);
        $this->assertSame(1, CashMovement::where('type', CashMovementType::ReparationSav)->count());

        $second = $this->openedAfterSale();
        $this->actAs($this->gerantA);
        $this->post(route('sav.refuse', $second), ['decision_note' => ''])->assertSessionHasErrors('decision_note');
        $this->post(route('sav.refuse', $second), ['decision_note' => 'Écran cassé par une chute'])->assertRedirect(route('sav.show', $second));
        $this->assertSame(AfterSaleStatus::Refuse, $second->fresh()->status);
        $this->get(route('sav.ticket', $second))->assertNotFound();
    }

    public function test_echange_http_avec_apercu_du_complement(): void
    {
        $afterSale = $this->openedAfterSale();
        $replacement = $this->deviceIn($this->a, ['sale_price' => 280000]);
        $cheaper = $this->deviceIn($this->a, ['sale_price' => 200000]);

        $this->actAs($this->gerantA);
        $this->get(route('sav.show', [$afterSale, 'remplacant' => $cheaper->imei]))->assertOk()
            ->assertSee('Le remplaçant doit coûter au moins');
        $this->get(route('sav.show', [$afterSale, 'remplacant' => $replacement->imei]))->assertOk()
            ->assertSee('Complément')->assertSee(fcfa(30000))->assertSee('name="idempotency_key"', false);

        $payload = ['imei' => $replacement->imei, 'idempotency_key' => (string) Str::uuid(), 'payments' => [['method' => 'especes', 'amount' => 30000]]];
        $this->post(route('sav.exchange', $afterSale), $payload)->assertRedirect(route('sav.show', $afterSale));
        $this->post(route('sav.exchange', $afterSale), $payload)->assertSessionHas('warning', 'Ce SAV est déjà traité.');

        $this->assertSame(AfterSaleDecision::Echange, $afterSale->fresh()->decision);
        $this->assertSame(1, Payment::where('after_sale_id', $afterSale->id)->count());
        $this->assertSame(250000 + 30000, $this->drawer($this->a)['especes']);
    }

    public function test_ticket_echange_montre_les_deux_imei_le_complement_et_la_garantie(): void
    {
        [$afterSale, $replacement] = $this->exchanged();

        $this->actAs($this->vendeurA);
        $this->get(route('sav.ticket', $afterSale))->assertOk()
            ->assertSee($afterSale->number)
            ->assertSee($afterSale->device->imei)
            ->assertSee($replacement->imei)
            ->assertSee('Complément')
            ->assertSee(fcfa(30000))
            ->assertSee('18/01/2027');
        $this->get(route('sav.pdf', $afterSale))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_le_ticket_ne_montre_aucun_cout(): void
    {
        [$afterSale] = $this->exchanged();

        $this->actAs($this->patron);
        $this->get(route('sav.show', $afterSale))->assertOk()->assertSee(fcfa(211111));
        $this->get(route('sav.ticket', $afterSale))->assertOk()
            ->assertDontSee(fcfa(211111))->assertDontSee(fcfa(200000))
            ->assertDontSee('revient')->assertDontSee('Bénéfice');

        $this->actAs($this->gerantA);
        $this->get(route('sav.show', $afterSale))->assertOk()->assertDontSee(fcfa(211111));
    }

    public function test_fiche_vente_propose_le_sav_sous_garantie_seulement(): void
    {
        $covered = $this->soldDevice(30);
        $uncovered = $this->soldDevice(0);
        $saleCovered = $this->saleOf($covered);
        $saleUncovered = $this->saleOf($uncovered);

        $this->actAs($this->vendeurA);
        $this->get(route('ventes.show', $saleCovered))->assertOk()
            ->assertSee('Ouvrir un SAV')->assertSee(route('sav.create', ['imei' => $covered->imei]), false);
        $this->get(route('ventes.show', $saleUncovered))->assertOk()->assertDontSee('Ouvrir un SAV');

        // SAV ouvert : plus de bouton, le SAV est listé sur la fiche.
        $afterSale = $this->openedAfterSale($covered);
        $this->actAs($this->vendeurA);
        $this->get(route('ventes.show', $saleCovered))->assertOk()
            ->assertDontSee('Ouvrir un SAV')->assertSee(route('sav.show', $afterSale));
        $this->get(route('appareils.show', $covered))->assertOk()->assertSee(route('sav.show', $afterSale));

        // Garantie passée : plus de bouton.
        $other = $this->soldDevice(30);
        $this->travel(31)->days();
        $this->actAs($this->vendeurA);
        $this->get(route('ventes.show', $this->saleOf($other)))->assertOk()->assertDontSee('Ouvrir un SAV');
    }

    public function test_historique_appareil_lie_le_sav(): void
    {
        $afterSale = $this->openedAfterSale();
        $this->actAs($this->gerantA);
        app(RefundAfterSale::class)->handle($this->gerantA, $afterSale, CashPlace::Tiroir, CashBucket::Especes, null);

        $this->get(route('appareils.show', $afterSale->device_id))->assertOk()
            ->assertSee('Retour SAV n° '.$afterSale->number)
            ->assertSee(route('sav.show', $afterSale));

        // Ligne de caisse du remboursement : lien vers le SAV.
        $this->get(route('caisse.index'))->assertOk()->assertSee(route('sav.show', $afterSale));
    }

    public function test_appareil_rendu_puis_transfere_reste_lisible_sans_fuite(): void
    {
        $afterSale = $this->openedAfterSale();
        $this->actAs($this->gerantA);
        app(RefundAfterSale::class)->handle($this->gerantA, $afterSale, CashPlace::Tiroir, CashBucket::Especes, null);
        $this->actAs($this->patron);
        $afterSale->device->update(['shop_id' => $this->b->id]);
        $imei = $afterSale->device->imei;

        $this->actAs($this->vendeurA);
        $this->get(route('sav.index'))->assertOk()->assertSee($afterSale->number)->assertSee($imei);
        $this->get(route('sav.show', $afterSale))->assertOk()->assertSee($imei)
            ->assertDontSee(route('appareils.show', $afterSale->device_id))->assertDontSee('Ville Beta');
        $this->get(route('ventes.show', $afterSale->sale_id))->assertOk()->assertSee($imei)
            ->assertDontSee(route('appareils.show', $afterSale->device_id))->assertDontSee('Ville Beta');
        $this->get(route('sav.ticket', $afterSale))->assertOk()->assertSee($imei)->assertDontSee('Ville Beta');
    }

    public function test_un_vendeur_de_a_ne_lit_pas_les_sav_de_b(): void
    {
        $device = $this->deviceIn($this->b);
        $this->sell(['warranty_days' => 30, 'imeis' => [$device->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]], $this->vendeurB);
        $this->actAs($this->vendeurB);
        $afterSale = app(OpenAfterSale::class)->handle($this->vendeurB, $device->fresh(), 'Ne charge plus', (string) Str::uuid());

        $this->actAs($this->vendeurA);
        $this->get(route('sav.show', $afterSale))->assertNotFound();
        $this->get(route('sav.ticket', $afterSale))->assertNotFound();
        $this->get(route('sav.index'))->assertOk()->assertDontSee($afterSale->number)->assertSee('Aucun SAV');
        $this->post(route('sav.store'), ['imei' => $device->imei, 'reason' => 'Test', 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors(['imei' => 'IMEI introuvable dans le stock de cette boutique.']);

        $this->actAs($this->gerantA);
        $this->post(route('sav.refuse', $afterSale), ['decision_note' => 'Non'])->assertNotFound();
    }

    public function test_journal_sav_lisible_cout_reserve_aux_marges(): void
    {
        [$afterSale, $replacement] = $this->exchanged();
        $activity = Activity::withoutGlobalScopes()->where('log_name', 'sav')->where('description', 'Appareil échangé')->sole();

        $this->actAs($this->gerantA);
        $rows = ActivityPresenter::changes('sav', $activity->properties->toArray());
        $this->assertContains(['label' => 'SAV', 'old' => '', 'new' => $afterSale->number], $rows);
        $this->assertContains(['label' => 'Remplaçant', 'old' => '', 'new' => 'IMEI '.$replacement->imei.' · '.fcfa(280000)], $rows);
        $this->assertContains(['label' => 'Complément', 'old' => '', 'new' => fcfa(30000)], $rows);
        $this->assertContains(['label' => 'Statut', 'old' => 'À décider', 'new' => 'Terminé'], $rows);
        $this->assertNotContains('Coût du remplaçant', array_column($rows, 'label'));

        $this->actAs($this->patron);
        $rows = ActivityPresenter::changes('sav', $activity->properties->toArray());
        $this->assertContains(['label' => 'Coût du remplaçant', 'old' => '', 'new' => fcfa(211111)], $rows);
    }

    public function test_menu_et_accueil(): void
    {
        $this->assertContains('SAV', array_column(Navigation::for($this->vendeurA), 'label'));
        $this->assertLessThanOrEqual(5, count(Navigation::bottom($this->vendeurA)));
        $this->assertLessThanOrEqual(5, count(Navigation::bottom($this->patron)));

        $this->openedAfterSale();
        $this->actAs($this->gerantA);
        $this->get(route('dashboard'))->assertOk()->assertSee('SAV à décider')->assertSee(route('sav.index', ['statut' => 'ouvert']), false);
        $this->actAs($this->vendeurA);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('SAV à décider');
    }
}
