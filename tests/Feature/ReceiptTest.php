<?php

namespace Tests\Feature;

use App\Actions\Sales\CancelSale;
use App\Http\Controllers\ReceiptController;
use App\Models\Sale;
use App\Support\Phone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsSales;
use Tests\TestCase;

class ReceiptTest extends TestCase
{
    use BuildsSales, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    private function paid(array $overrides = []): Sale
    {
        $this->actAs($this->patron);
        $phone = $this->deviceIn($this->a);

        return $this->sell($overrides + [
            'imeis' => [$phone->imei],
            'discount' => 10000,
            'payments' => [
                ['method' => 'especes', 'amount' => 140000],
                ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'ABC123', 'amount' => 100000],
            ],
        ]);
    }

    public function test_ticket_contient_les_donnees_de_la_boutique_et_de_la_vente(): void
    {
        $sale = $this->paid();
        $imei = $sale->items->first()->label;

        $response = $this->get(route('ventes.ticket', $sale))->assertOk();
        $response->assertSee($this->a->name)->assertSee($this->a->address)
            ->assertSee(Phone::format($this->a->phone_1))
            ->assertSee('ABG-V00001')->assertSee($imei, false)
            ->assertSee('Wave')->assertSee('réf ABC123')
            ->assertSee($this->customer->name)
            ->assertSee('Remise')->assertSee(fcfa(240000))
            ->assertSee('58mm', false);
    }

    public function test_garantie_et_date_de_fin(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 10:00', 'Africa/Abidjan'));
        $sale = $this->paid(['warranty_days' => 90]);
        $this->get(route('ventes.ticket', $sale))->assertSee("Garantie : 90 jours, jusqu'au 19/03/2027", false);

        $sans = $this->paid(['warranty_days' => 0]);
        $this->get(route('ventes.ticket', $sans))->assertSee('Sans garantie');
    }

    public function test_pdf_a5_se_genere(): void
    {
        $sale = $this->paid();
        $response = $this->get(route('ventes.pdf', $sale))->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('recu-ABG-V00001.pdf', $response->headers->get('Content-Disposition'));
        // Polices réduites aux caractères utilisés : sans cela, le reçu pèse 900 Ko.
        $this->assertLessThan(150_000, strlen($response->getContent()));
    }

    public function test_recu_d_une_vente_annulee_porte_la_mention(): void
    {
        $sale = $this->paid();
        app(CancelSale::class)->handle($this->patron, $sale, 'Client revenu sur sa décision');

        $this->get(route('ventes.ticket', $sale))->assertSee('ANNULÉE')->assertSee('Client revenu sur sa décision');
        $this->get(route('ventes.pdf', $sale))->assertOk();
    }

    public function test_pas_de_recu_avant_encaissement(): void
    {
        $this->actAs($this->patron);
        $sale = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'discount' => 20000]);
        $this->assertNull($sale->number);

        $this->get(route('ventes.ticket', $sale))->assertNotFound();
        $this->get(route('ventes.pdf', $sale))->assertNotFound();
    }

    public function test_le_recu_ne_montre_aucun_cout(): void
    {
        $sale = $this->paid();
        $cost = $sale->items->first()->unit_cost;
        $this->assertSame(200000, $cost);
        $bare = number_format($cost, 0, '', "\u{00A0}");

        $this->get(route('ventes.ticket', $sale))->assertDontSee($bare)->assertDontSee((string) $cost)->assertDontSee(fcfa($cost))->assertDontSee('Bénéfice');

        // Le PDF est compressé : on contrôle le HTML qui lui sert de source.
        $html = view('receipts.a5', app(ReceiptController::class)->data($sale))->render();
        $this->assertStringContainsString(fcfa(250000), $html);
        $this->assertStringNotContainsString($bare, $html);
        $this->assertStringNotContainsString((string) $cost, $html);
        $this->assertStringNotContainsString('Bénéfice', $html);
    }

    public function test_vendeur_b_ne_lit_pas_le_recu_de_a(): void
    {
        $sale = $this->paid();
        $this->actAs($this->vendeurB);
        $this->get(route('ventes.ticket', $sale))->assertNotFound();
        $this->get(route('ventes.pdf', $sale))->assertNotFound();
    }

    public function test_la_fiche_vente_propose_les_deux_recus(): void
    {
        $sale = $this->paid();
        $this->get(route('ventes.show', $sale))
            ->assertSee(route('ventes.ticket', $sale), false)->assertSee(route('ventes.pdf', $sale), false);
    }

    public function test_le_logo_de_la_boutique_passe_avant_celui_de_nonke(): void
    {
        Storage::fake('public');
        $sale = $this->paid();
        $default = base64_encode(file_get_contents(public_path('img/logo-ticket.png')));
        $this->get(route('ventes.ticket', $sale))->assertSee($default, false);
        $this->get(route('ventes.pdf', $sale))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $own = file_get_contents(public_path('img/icone-48.png'));
        Storage::disk('public')->put('shops/1/logo.png', $own);
        $this->a->update(['logo_path' => 'shops/1/logo.png']);
        $this->get(route('ventes.ticket', $sale))->assertSee(base64_encode($own), false)->assertDontSee($default, false);

        // Fichier disparu : le reçu s'imprime quand même.
        Storage::disk('public')->delete('shops/1/logo.png');
        $this->get(route('ventes.ticket', $sale))->assertOk()->assertSee($default, false);
    }

    public function test_le_manifeste_et_ses_icones_existent(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['icons'] as $icon) {
            $size = getimagesize(public_path($icon['src']));
            $this->assertSame($icon['sizes'], "{$size[0]}x{$size[1]}");
        }
        $this->get('/connexion')->assertOk();
    }
}
