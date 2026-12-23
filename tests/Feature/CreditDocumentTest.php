<?php

namespace Tests\Feature;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\OpenAfterSale;
use App\Http\Controllers\CreditDocumentController;
use App\Models\Activity;
use App\Models\CustomerIdentity;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

class CreditDocumentTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
    }

    private function contract($plan): string
    {
        return html_entity_decode(view('contracts.v1', CreditDocumentController::contractData($plan))->render(), ENT_QUOTES);
    }

    public function test_contrat_en_deux_exemplaires_avec_les_valeurs_figees(): void
    {
        $this->a->update(['rccm' => 'CI-ABG-2026-B-1']);
        $this->identify($this->a);
        $plan = $this->prepareCredit($this->creditDevice($this->a));
        $html = $this->contract($plan);

        foreach (['ABG-C0001', 'CI-0001', $plan->device->imei, 'Awa Koné', fcfa(90000), '23/03/2027', '26/12/2026', 'CI-ABG-2026-B-1', '1 % du montant impayé', 'les sommes versées sur le prix'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame(2, substr_count($html, 'Annexe 3. Demande'));
        // Défaut de paiement : la somme due se recouvre, le téléphone ne se reprend pas.
        $this->assertStringContainsString('Le Vendeur ne reprend pas le téléphone pour défaut de paiement', $html);
        $this->assertStringNotContainsString('restitution', $html);
        // Champs vides : la mention disparaît. La clause de blocage n'est pas imprimée.
        foreach (['ARTCI', 'compte contribuable', 'Wave) au numéro', 'Blocage à distance', '[', 'ne dépasse pas 0'] as $text) {
            $this->assertStringNotContainsString($text, substr($html, strpos($html, '</style>')));
        }

        // Réglages, client et boutique changés : la réimpression est identique.
        app(Settings::class)->setMany(['penalite_valeur' => 9]);
        $this->customer->update(['phone' => '0799999999', 'name' => 'Autre Nom']);
        $this->a->update(['rccm' => 'AUTRE']);
        $this->assertSame($html, $this->contract($plan->fresh()));

        $this->get(route('credits.contract', $plan))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->travel(1)->days();
        $this->get(route('credits.contract', $plan))->assertRedirect(route('credits.show', $plan))->assertSessionHasErrors('credit');
    }

    public function test_contrat_journalier_se_genere(): void
    {
        $this->identify($this->a);
        $plan = $this->prepareCredit($this->creditDevice($this->a), ['rhythm' => 'journalier', 'installment_amount' => 1035, 'warranty_days' => 0]);
        $html = $this->contract($plan);
        $this->assertStringContainsString('87 échéances de '.fcfa(1035).', la dernière de '.fcfa(990), $html);
        $this->assertStringContainsString('ne donne pas de garantie particulière', $html);
        $this->get(route('credits.contract', $plan))->assertOk();
    }

    public function test_recus_et_attestation(): void
    {
        $plan = $this->credit($this->a);
        $ticket = html_entity_decode($this->get(route('ventes.ticket', $plan->sale))->assertOk()->getContent(), ENT_QUOTES);
        foreach (['Crédit ABG-C0001', 'Acompte payé', fcfa(60000), 'Reste à payer', fcfa(90000), '23/01/2027'] as $text) {
            $this->assertStringContainsString($text, $ticket);
        }
        $this->get(route('credits.settled', $plan))->assertNotFound();

        $this->travelTo('2027-01-26 10:00:00');
        $payment = $this->payCredit($plan, 30300);
        $this->get(route('credits.payments.ticket', [$plan, $payment]))->assertOk()
            ->assertSee('ABG-E00001')->assertSee('dont pénalité')->assertSee(fcfa(60000))->assertSee('23/02/2027');
        $this->get(route('credits.payments.pdf', [$plan, $payment]))->assertOk();
        // Le reçu de l'acompte ne prend pas les échéances.
        $this->get(route('ventes.ticket', $plan->sale))->assertDontSee(fcfa(30300));

        $this->payCredit($plan, 60000);
        $this->get(route('credits.settled', $plan))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_recu_d_echange_cite_le_contrat(): void
    {
        $plan = $this->credit($this->a);
        $replacement = $this->creditDevice($this->a);
        $this->actAs($this->gerantA);
        $afterSale = app(OpenAfterSale::class)->handle($this->gerantA, $plan->device, 'Panne', (string) Str::uuid());
        app(ExchangeDevice::class)->handle($this->gerantA, $afterSale, $replacement->imei, [], (string) Str::uuid());

        $this->get(route('sav.ticket', $afterSale))->assertOk()->assertSee('Avenant au contrat de crédit ABG-C0001')->assertSee($replacement->imei);
    }

    public function test_piece_d_identite_privee_et_journalisee(): void
    {
        $url = route('clients.pieces.store', $this->customer);
        $data = ['type' => 'cni', 'number' => 'CI-9876', 'issued_on' => '2022-01-10', 'expires_on' => '2032-01-09'];
        $this->actAs($this->vendeurA);
        $this->postJson($url, $data)->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->postJson($url, ['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')] + $data)->assertStatus(422);
        $this->postJson($url, ['photo' => UploadedFile::fake()->image('piece.jpg')] + $data)->assertCreated()
            ->assertJson(['expired' => false])->assertDontSee('CI-9876');

        $identity = CustomerIdentity::withoutGlobalScopes()->sole();
        $this->assertStringStartsWith("boutiques/{$this->a->id}/identites/", $identity->photo_path);
        Storage::disk('local')->assertExists($identity->photo_path);

        $this->get(route('pieces.photo', $identity))->assertOk();
        $this->assertSame(1, Activity::withoutGlobalScopes()->where('description', "Pièce d'identité consultée")->where('causer_id', $this->vendeurA->id)->count());

        // Ni une autre boutique, ni un vendeur sans le droit ; le patron, si.
        $this->actAs($this->gerantB);
        $this->get(route('pieces.photo', $identity))->assertNotFound();
        $this->get(route('clients.show', $this->customer))->assertOk()->assertDontSee('CI-9876');
        $this->actAs($this->vendeurA);
        $this->vendeurA->revokePermissionTo('credits.creer');
        $this->get(route('pieces.photo', $identity))->assertForbidden();
        $this->get(route('clients.show', $this->customer))->assertOk()->assertDontSee('CI-9876');
        $this->actAs($this->patron);
        $this->get(route('pieces.photo', $identity))->assertOk();
    }

    public function test_photo_du_contrat_signe(): void
    {
        $this->identify($this->a);
        $plan = $this->prepareCredit($this->creditDevice($this->a));
        $url = route('credits.sign', $plan);
        $this->post($url, ['payments' => $this->cash(60000)])->assertSessionHasErrors('photos');
        // Acompte faux : la photo envoyée ne reste pas sur le disque.
        $this->post($url, ['payments' => $this->cash(1000), 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertSessionHasErrors('payments');
        $this->assertSame([], Storage::disk('local')->allFiles("boutiques/{$this->a->id}/contrats"));

        $this->post($url, ['payments' => $this->cash(60000), 'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]])
            ->assertSessionHasNoErrors()->assertRedirect(route('credits.show', $plan));
        $this->assertCount(2, $plan->fresh()->signed_photos);
        $this->get(route('credits.signed-photo', [$plan, 1]))->assertOk();
        $this->get(route('credits.signed-photo', [$plan, 2]))->assertNotFound();

        $this->actAs($this->gerantB);
        $this->get(route('credits.signed-photo', [$plan, 0]))->assertNotFound();
        $this->get(route('credits.contract', $plan))->assertNotFound();
    }
}
