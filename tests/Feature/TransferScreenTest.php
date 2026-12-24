<?php

namespace Tests\Feature;

use App\Enums\DeviceStatus;
use App\Enums\TransferStatus;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTransfers;
use Tests\TestCase;

class TransferScreenTest extends TestCase
{
    use BuildsTransfers, RefreshDatabase;

    private Accessory $chargeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShops();
        $this->chargeur = Accessory::factory()->create(['name' => 'Chargeur USB-C']);
    }

    public function test_le_vendeur_n_a_pas_acces(): void
    {
        $vendeur = User::factory()->vendeur($this->a)->create();

        $this->actingAs($vendeur)->get('/transferts')->assertForbidden();
        $this->get('/transferts/creer')->assertForbidden();
        $this->assertNotContains('transferts.index', array_column(Navigation::for($vendeur), 'route'));
        $this->assertContains('transferts.index', array_column(Navigation::for($this->gerantA), 'route'));
    }

    public function test_envoi_depuis_l_ecran(): void
    {
        $device = $this->deviceIn($this->a);
        $product = $this->productIn($this->a, $this->chargeur);

        $response = $this->actingAs($this->gerantA)->post('/transferts', [
            'to_shop_id' => $this->b->id,
            'idempotency_key' => (string) Str::uuid(),
            'note' => 'Par le car de 8 h',
            'imeis' => [$device->imei],
            'accessories' => [['product_id' => $product->id, 'quantity' => 2]],
        ]);

        $transfer = StockTransfer::withoutGlobalScopes()->sole();
        $response->assertRedirect("/transferts/{$transfer->id}")->assertSessionHas('status', 'Transfert envoyé.');
        $this->assertSame(DeviceStatus::EnTransit, $device->fresh()->status);
    }

    public function test_erreur_de_regle_affichee_sur_le_champ(): void
    {
        $this->actingAs($this->gerantA)->post('/transferts', [
            'to_shop_id' => $this->b->id,
            'idempotency_key' => (string) Str::uuid(),
            'imeis' => ['490154203237518'],
        ])->assertSessionHasErrors('imeis.0');
    }

    public function test_le_patron_en_vue_toutes_choisit_la_boutique_d_envoi(): void
    {
        $device = $this->deviceIn($this->a);

        $this->actingAs($this->patron)->post('/transferts', [
            'to_shop_id' => $this->b->id, 'idempotency_key' => (string) Str::uuid(), 'imeis' => [$device->imei],
        ])->assertSessionHasErrors('from_shop_id');

        $this->post('/transferts', [
            'from_shop_id' => $this->a->id, 'to_shop_id' => $this->b->id,
            'idempotency_key' => (string) Str::uuid(), 'imeis' => [$device->imei],
        ])->assertSessionHasNoErrors();
        $this->assertSame(DeviceStatus::EnTransit, $device->fresh()->status);
    }

    public function test_reception_depuis_l_ecran(): void
    {
        $device = $this->deviceIn($this->a);
        $transfer = $this->send([$device->imei]);
        $item = $transfer->items()->sole();

        $this->actingAs($this->gerantB)->get("/transferts/{$transfer->id}/reception")->assertOk()->assertSee($device->imei);
        $this->post("/transferts/{$transfer->id}/reception", ['received_devices' => [$item->id]])
            ->assertRedirect("/transferts/{$transfer->id}");

        $this->assertSame($this->b->id, Device::withoutGlobalScopes()->find($device->id)->shop_id);
        $this->assertSame(TransferStatus::Recu, $transfer->fresh()->status);
    }

    public function test_case_decochee_signale_un_manquant(): void
    {
        $device = $this->deviceIn($this->a);
        $transfer = $this->send([$device->imei]);

        $this->actingAs($this->gerantB)->post("/transferts/{$transfer->id}/reception", ['received_devices' => []]);

        $this->assertSame(TransferStatus::ARegler, $transfer->fresh()->status);
    }

    public function test_quantite_recue_invalide_est_refusee(): void
    {
        $product = $this->productIn($this->a, $this->chargeur);
        $transfer = $this->send([], [['product_id' => $product->id, 'quantity' => 3]]);
        $item = $transfer->items()->sole();
        $this->actingAs($this->gerantB);

        foreach ([-1, 'abc', ''] as $bad) {
            $this->post("/transferts/{$transfer->id}/reception", ['received' => [$item->id => $bad]])
                ->assertSessionHasErrors("received.{$item->id}");
        }
        $this->assertSame(TransferStatus::EnTransit, $transfer->fresh()->status);
    }

    public function test_boutons_selon_le_role(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);

        $this->actingAs($this->gerantA)->get("/transferts/{$transfer->id}")
            ->assertOk()->assertSee('Annuler le transfert')->assertDontSee('Recevoir');
        $this->actingAs($this->gerantB)->get("/transferts/{$transfer->id}")
            ->assertOk()->assertSee('Recevoir')->assertDontSee('Annuler le transfert');
        $this->actingAs($this->gerantC)->get("/transferts/{$transfer->id}")->assertNotFound();

        $transfer->update(['status' => TransferStatus::ARegler]);
        $this->actingAs($this->patron)->get("/transferts/{$transfer->id}")->assertSee("Régler l'écart", false);
        $this->actingAs($this->gerantA)->get("/transferts/{$transfer->id}")->assertDontSee("Régler l'écart", false);
    }

    public function test_annulation_depuis_l_ecran(): void
    {
        $device = $this->deviceIn($this->a);
        $transfer = $this->send([$device->imei]);

        $this->actingAs($this->gerantB)->patch("/transferts/{$transfer->id}/annuler")->assertForbidden();
        $this->actingAs($this->gerantA)->patch("/transferts/{$transfer->id}/annuler", ['reason' => 'Erreur'])
            ->assertRedirect("/transferts/{$transfer->id}");
        $this->assertSame(TransferStatus::Annule, $transfer->fresh()->status);
    }

    public function test_reglement_depuis_l_ecran(): void
    {
        $device = $this->deviceIn($this->a);
        $transfer = $this->send([$device->imei]);
        $item = $transfer->items()->sole();
        $this->actingAs($this->gerantB)->post("/transferts/{$transfer->id}/reception", ['received_devices' => []]);

        $this->actingAs($this->gerantA)->get("/transferts/{$transfer->id}/reglement")->assertForbidden();
        $this->actingAs($this->patron)->get("/transferts/{$transfer->id}/reglement")->assertOk();
        $this->post("/transferts/{$transfer->id}/reglement", ['resolutions' => [$item->id => 'perdu'], 'note' => ''])
            ->assertSessionHasErrors('note');
        $this->post("/transferts/{$transfer->id}/reglement", ['resolutions' => [$item->id => 'perdu'], 'note' => 'Perdu en route'])
            ->assertRedirect("/transferts/{$transfer->id}");
        $this->assertSame(TransferStatus::Regle, $transfer->fresh()->status);
    }

    public function test_aucun_cout_dans_la_fiche_transfert_sans_marges(): void
    {
        $product = $this->productIn($this->a, $this->chargeur, 10, 1777);
        $device = $this->deviceIn($this->a, ['acquisition_cost' => 88888]);
        $transfer = $this->send([$device->imei], [['product_id' => $product->id, 'quantity' => 2]]);

        foreach (["/transferts/{$transfer->id}", "/transferts/{$transfer->id}/reception"] as $url) {
            $this->actingAs($this->gerantB)->get($url)->assertOk()
                ->assertDontSee("1\u{00A0}777")->assertDontSee('1777')->assertDontSee("88\u{00A0}888")->assertDontSee('88888');
        }
    }

    public function test_badge_alerte_et_compteurs_accueil(): void
    {
        $transfer = $this->send([$this->deviceIn($this->a)->imei]);
        $transfer->update(['sent_at' => now()->subHours(25)]);

        foreach ([$this->gerantA, $this->gerantB, $this->patron] as $user) {
            $this->actingAs($user)->get('/transferts?onglet=historique')->assertOk()->assertSee('En alerte');
        }
        $home = $this->actingAs($this->gerantB)->get('/');
        $this->assertTask($home, 1, 'Transfert à recevoir');
        $this->assertTask($home, 1, 'Transfert en alerte');
        $this->assertTask($this->actingAs($this->patron)->get('/'), 1, 'Transfert en alerte');
        $this->actingAs($this->gerantC)->get('/')->assertDontSee('Transfert en alerte');

        $transfer->update(['status' => TransferStatus::ARegler]);
        $this->actingAs($this->patron)->get('/')->assertSee('Transfert à régler');
    }

    public function test_onglets_de_la_liste(): void
    {
        $toB = $this->send([$this->deviceIn($this->a)->imei]);

        $this->actingAs($this->gerantB)->get('/transferts?onglet=recevoir')->assertSee($toB->number);
        $this->actingAs($this->gerantB)->get('/transferts?onglet=envoyes')->assertDontSee($toB->number);
        $this->actingAs($this->gerantA)->get('/transferts?onglet=envoyes')->assertSee($toB->number);
    }

    public function test_imei_lookup_ne_revele_pas_une_autre_boutique(): void
    {
        $mine = $this->deviceIn($this->a);
        $elsewhere = $this->deviceIn($this->c);

        $this->actingAs($this->gerantA)->getJson('/transferts/imei?imei='.$mine->imei)->assertOk()->assertJsonStructure(['model', 'sale_price']);
        $this->getJson('/transferts/imei?imei='.$elsewhere->imei)->assertNotFound()->assertDontSee('Gamma');
    }
}
