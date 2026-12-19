<?php

namespace Tests\Feature;

use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\ChangeDiscount;
use App\Actions\Sales\CollectSale;
use App\Actions\Sales\RecordSale;
use App\Actions\Sales\ReviewDiscount;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\ReceiptController;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Support\DiscountSplit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Concerns\BuildsSales;
use Tests\TestCase;

/** Points mineurs de la revue de l'étape 4. */
class ReviewMinorsStage4Test extends TestCase
{
    use BuildsSales, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    private function cash(int $amount): array
    {
        return [['method' => 'especes', 'amount' => $amount]];
    }

    /** Vente en attente de A (remise de 20 000 sur 250 000, plafond 12 500). */
    private function pending(): Sale
    {
        return $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'discount' => 20000]);
    }

    private function violation(callable $fn): StockRuleViolation
    {
        try {
            $fn();
        } catch (StockRuleViolation $e) {
            return $e;
        }
        $this->fail('Aucun refus.');
    }

    // --- Clients -----------------------------------------------------------------------------------------

    public function test_doublon_de_numero_en_concurrence_donne_une_erreur_de_validation(): void
    {
        Customer::creating(function (Customer $c) {
            // Un autre vendeur crée le même numéro entre la validation et l'écriture.
            DB::table('customers')->insert(['name' => 'Awa Traoré', 'phone' => $c->phone, 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->actAs($this->vendeurA);
        $this->post('/clients', ['name' => 'Autre', 'phone' => '0707123456'])
            ->assertSessionHasErrors(['phone' => 'Ce numéro est déjà celui de Awa Traoré.']);
        $this->assertSame(0, Customer::where('name', 'Autre')->count());
    }

    public function test_doublon_de_numero_en_concurrence_a_la_modification(): void
    {
        $customer = Customer::factory()->create(['phone' => '0101010101']);
        Customer::updating(function (Customer $c) {
            DB::table('customers')->insert(['name' => 'Awa Traoré', 'phone' => '0707123456', 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->actAs($this->vendeurA);
        $this->put(route('clients.update', $customer), ['name' => 'Koffi', 'phone' => '0707123456'])
            ->assertSessionHasErrors(['phone' => 'Ce numéro est déjà celui de Awa Traoré.']);
        $this->assertSame('0101010101', $customer->fresh()->phone);
    }

    public function test_numero_d_une_fiche_archivee_le_dit(): void
    {
        Customer::factory()->create(['name' => 'Awa Traoré', 'phone' => '0707123456', 'archived_at' => now()]);

        $this->actAs($this->vendeurA);
        $this->post('/clients', ['name' => 'Autre', 'phone' => '0707123456'])
            ->assertSessionHasErrors(['phone' => 'Ce numéro est déjà celui de Awa Traoré (fiche archivée).']);
    }

    public function test_fiche_client_vide_selon_la_vue(): void
    {
        $this->actAs($this->vendeurA);
        $this->get(route('clients.show', $this->customer))->assertSee('Aucun achat dans cette boutique.');

        $this->actAs($this->patron);
        $this->get(route('clients.show', $this->customer))->assertSee('Aucun achat.')->assertDontSee('dans cette boutique');
    }

    // --- Modèle Sale -------------------------------------------------------------------------------------

    public function test_plafond_de_remise_arrondi_a_l_inferieur(): void
    {
        $sale = new Sale(['subtotal' => 256000]);
        $this->assertSame(12800, $sale->discountCap());
        $this->assertSame(12800, Sale::capFor(256000));
        $this->assertSame(0, Sale::capFor(19));
        $this->assertSame(1, Sale::capFor(39));
    }

    public function test_net_encaisse_garantie_et_numero_affiche(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 10:00', 'Africa/Abidjan'));
        $sale = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'warranty_days' => 90, 'payments' => $this->cash(250000)]);

        $this->assertSame(250000, $sale->netPaid());
        $this->assertSame('2027-03-19', $sale->warrantyEndsAt()->toDateString());
        $this->assertSame('ABG-V00001', $sale->displayNumber());

        $none = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'warranty_days' => 0, 'payments' => $this->cash(250000)]);
        $this->assertNull($none->warrantyEndsAt());

        $pending = $this->pending();
        $this->assertNull($pending->number);
        $this->assertNull($pending->warrantyEndsAt());
        $this->assertSame(0, $pending->netPaid());
        $this->assertSame('Vente en attente n° '.$pending->id, $pending->displayNumber());

        $pending->warranty_days = 30;
        $this->assertNull($pending->warrantyEndsAt(), 'Vente non payée : pas de fin de garantie.');
    }

    public function test_une_vente_et_ses_lignes_ne_se_suppriment_pas(): void
    {
        $sale = $this->pending();

        try {
            $sale->items->first()->delete();
            $this->fail('Ligne supprimée.');
        } catch (LogicException) {
        }
        try {
            $sale->delete();
            $this->fail('Vente supprimée.');
        } catch (LogicException) {
        }
        $this->assertSame(1, SaleItem::where('sale_id', $sale->id)->count());
        $this->assertNotNull(Sale::find($sale->id));
    }

    public function test_remise_et_garantie_doivent_etre_des_entiers_positifs(): void
    {
        foreach (['discount' => ['abc', '1.5', 1.5, -1, '-5'], 'warranty_days' => ['x', '2.5', 2.5, -3]] as $field => $values) {
            foreach ($values as $value) {
                $e = $this->violation(fn () => $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], $field => $value]));
                $this->assertArrayHasKey($field, $e->errors, "$field = ".var_export($value, true));
            }
        }
        $this->assertSame(0, Sale::count());

        $ok = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'warranty_days' => '30', 'discount' => '0', 'payments' => $this->cash(250000)]);
        $this->assertSame(30, $ok->warranty_days);
    }

    public function test_boutique_desactivee_refuse_la_vente_meme_au_patron(): void
    {
        $device = $this->deviceIn($this->a);
        $this->a->update(['is_active' => false]);

        foreach ([$this->vendeurA, $this->patron] as $actor) {
            $e = $this->violation(fn () => $this->sell(['imeis' => [$device->imei], 'shop_id' => $this->a->id], $actor));
            $this->assertArrayHasKey('shop', $e->errors);
        }
        $this->assertSame(0, Sale::count());
        $this->assertSame(DeviceStatus::EnStock, $device->fresh()->status);
    }

    public function test_encaisser_refuse_un_appareil_plus_reserve(): void
    {
        $sale = $this->pending();
        app(ReviewDiscount::class)->handle($this->gerantA, $sale, true);
        $device = $sale->items->first()->item;
        $device->status = DeviceStatus::EnStock;
        $device->save();

        $this->actAs($this->vendeurA);
        $e = $this->violation(fn () => app(CollectSale::class)->handle($this->vendeurA, $sale->fresh(), $this->cash(230000)));
        $this->assertArrayHasKey('sale', $e->errors);
        $this->assertSame(SaleStatus::AEncaisser, $sale->fresh()->status);
        $this->assertNull($sale->fresh()->number);
    }

    public function test_numero_suit_le_plus_grand_numero_de_la_boutique(): void
    {
        Sale::factory()->create(['shop_id' => $this->a->id, 'status' => SaleStatus::Payee, 'number' => 'ABG-V00001', 'paid_at' => now()]);
        Sale::factory()->create(['shop_id' => $this->a->id, 'status' => SaleStatus::Payee, 'number' => 'ABG-V00003', 'paid_at' => now()]);

        $sale = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        $this->assertSame('ABG-V00004', $sale->number);
    }

    public function test_repartition_refuse_une_remise_superieure_aux_lignes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DiscountSplit::split([1000, 500], 1501);
    }

    public function test_double_envoi_apres_echec_renvoie_la_vente_existante(): void
    {
        $existing = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        $data = [
            'shop_id' => $this->a->id, 'idempotency_key' => $existing->idempotency_key,
            'imeis' => [$this->deviceIn($this->a)->imei], 'customer_id' => $this->customer->id,
        ];

        // L'autre requête n'est visible qu'après notre échec : la première lecture ne la voit pas.
        $double = new class($existing) extends RecordSale
        {
            private int $reads = 0;

            public function __construct(private Sale $sale) {}

            protected function existing(string $key): ?Sale
            {
                return $this->reads++ === 0 ? null : $this->sale;
            }

            protected function record(User $actor, array $data, int $shopId, array $imeis, array $accessories, int $discount, int $warranty): Sale
            {
                throw new StockRuleViolation(['imeis.0' => 'Cet appareil est « Vendu ».']);
            }
        };

        $this->actAs($this->vendeurA);
        $this->assertSame($existing->id, $double->handle($this->vendeurA, $data)->id);

        // Sans vente existante, l'erreur d'origine remonte.
        $alone = new class extends RecordSale
        {
            protected function existing(string $key): ?Sale
            {
                return null;
            }

            protected function record(User $actor, array $data, int $shopId, array $imeis, array $accessories, int $discount, int $warranty): Sale
            {
                throw new StockRuleViolation(['imeis.0' => 'Cet appareil est « Vendu ».']);
            }
        };
        $this->expectException(StockRuleViolation::class);
        $alone->handle($this->vendeurA, ['idempotency_key' => (string) Str::uuid()] + $data);
    }

    // --- ChangeDiscount, droits entre boutiques ----------------------------------------------------------

    public function test_changer_la_remise_exige_le_droit_et_refuse_le_negatif(): void
    {
        $sale = $this->pending();
        $this->vendeurA->revokePermissionTo('remises.accorder');
        $this->actAs($this->vendeurA);

        $e = $this->violation(fn () => app(ChangeDiscount::class)->handle($this->vendeurA, $sale, 5000));
        $this->assertArrayHasKey('discount', $e->errors);

        $this->vendeurA->givePermissionTo('remises.accorder');
        $this->actAs($this->vendeurA);
        $e = $this->violation(fn () => app(ChangeDiscount::class)->handle($this->vendeurA, $sale, -1));
        $this->assertArrayHasKey('discount', $e->errors);
        $this->assertSame(20000, $sale->fresh()->discount);
    }

    public function test_les_gens_de_l_autre_boutique_ne_touchent_pas_a_la_vente(): void
    {
        $sale = $this->pending();
        $toCollect = $this->pending();
        app(ReviewDiscount::class)->handle($this->gerantA, $toCollect, true);

        foreach ([$this->vendeurB, $this->gerantB] as $actor) {
            $this->actAs($actor);
            $this->assertFalse(ChangeDiscount::allowed($actor, $sale));
            $this->assertFalse(AbandonSale::allowed($actor, $sale));
            $this->assertFalse(CollectSale::allowed($actor, $toCollect->fresh()));

            foreach ([
                fn () => app(ChangeDiscount::class)->handle($actor, $sale, 1000),
                fn () => app(AbandonSale::class)->handle($actor, $sale),
                fn () => app(CollectSale::class)->handle($actor, $toCollect->fresh(), $this->cash(230000)),
            ] as $call) {
                try {
                    $call();
                    $this->fail('Action acceptée entre boutiques.');
                } catch (AuthorizationException) {
                }
            }
        }
        $this->assertSame(SaleStatus::EnAttente, $sale->fresh()->status);
        $this->assertSame(SaleStatus::AEncaisser, $toCollect->fresh()->status);
    }

    // --- Écrans ------------------------------------------------------------------------------------------

    public function test_onglet_en_attente_liste_aussi_refusee_et_a_encaisser(): void
    {
        $waiting = $this->pending();
        $refused = $this->pending();
        app(ReviewDiscount::class)->handle($this->gerantA, $refused, false, 'Non');
        $toCollect = $this->pending();
        app(ReviewDiscount::class)->handle($this->gerantA, $toCollect, true);
        $abandoned = $this->pending();
        app(AbandonSale::class)->handle($this->vendeurA, $abandoned);

        $this->actAs($this->vendeurA);
        $this->get('/ventes?onglet=attente')
            ->assertViewHas('sales', fn ($p) => $p->pluck('id')->sort()->values()->all() === collect([$waiting, $refused, $toCollect])->pluck('id')->sort()->values()->all());
    }

    public function test_le_vendeur_ne_valide_pas_une_remise_depuis_l_ecran(): void
    {
        $sale = $this->pending();
        $this->actAs($this->vendeurA);
        $this->post(route('ventes.review', $sale), ['decision' => 'accepter'])->assertForbidden();
        $this->assertSame(SaleStatus::EnAttente, $sale->fresh()->status);
    }

    public function test_encaisser_sans_droit_donne_403_avant_la_validation(): void
    {
        $sale = $this->pending();
        app(ReviewDiscount::class)->handle($this->gerantA, $sale, true);

        $this->vendeurA->revokePermissionTo('ventes.vendre');
        $this->actAs($this->vendeurA);
        $this->post(route('ventes.collect', $sale), ['payments' => [['method' => 'inconnu', 'amount' => 'x']]])->assertForbidden();

        // Vente non encaissable (déjà abandonnée) : 403 aussi, pas 422.
        $this->vendeurA->givePermissionTo('ventes.vendre');
        $this->actAs($this->vendeurA);
        app(AbandonSale::class)->handle($this->vendeurA, $sale->fresh());
        $this->post(route('ventes.collect', $sale), ['payments' => [['method' => 'inconnu']]])->assertForbidden();
    }

    public function test_dates_inversees_sont_echangees(): void
    {
        $sale = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        $day = $sale->created_at->toDateString();

        $this->actAs($this->vendeurA);
        $this->get('/ventes?onglet=toutes&du='.$day.'&au='.$sale->created_at->copy()->subDays(5)->toDateString())
            ->assertOk()->assertSee($sale->number);
        $this->get('/ventes?onglet=toutes&du='.$sale->created_at->copy()->subDays(5)->toDateString().'&au='.$day)
            ->assertSee($sale->number);
    }

    // --- Reçus -------------------------------------------------------------------------------------------

    public function test_recus_interdits_sans_droit_de_vente(): void
    {
        $sale = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        $this->vendeurA->revokePermissionTo('ventes.vendre');
        $this->actAs($this->vendeurA);

        $this->get(route('ventes.ticket', $sale))->assertForbidden();
        $this->get(route('ventes.pdf', $sale))->assertForbidden();
    }

    public function test_nom_du_client_echappe_dans_le_ticket_et_le_a5(): void
    {
        $customer = Customer::factory()->create(['name' => '<b>X&Y</b>']);
        $sale = $this->sell(['customer_id' => $customer->id, 'imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        $this->actAs($this->vendeurA);

        $ticket = $this->get(route('ventes.ticket', $sale))->assertOk()->getContent();
        $a5 = view('receipts.a5', app(ReceiptController::class)->data($sale))->render();

        foreach ([$ticket, $a5] as $html) {
            $this->assertStringContainsString('&lt;b&gt;X&amp;Y&lt;/b&gt;', $html);
            $this->assertStringNotContainsString('<b>X&Y</b>', $html);
        }
        $this->get(route('ventes.pdf', $sale))->assertOk();
    }

    public function test_garantie_d_un_jour_au_singulier(): void
    {
        $sale = $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'warranty_days' => 1, 'payments' => $this->cash(250000)]);
        $this->actAs($this->vendeurA);

        $this->get(route('ventes.ticket', $sale))->assertSee('Garantie : 1 jour,', false)->assertDontSee('1 jours');
    }

    // --- Historique appareil -----------------------------------------------------------------------------

    public function test_historique_sans_droit_de_vente_pas_de_lien_et_vendeur_sans_cout(): void
    {
        $device = $this->deviceIn($this->a);
        $sale = $this->sell(['imeis' => [$device->imei], 'payments' => $this->cash(250000)]);

        $this->actAs($this->vendeurA);
        $this->get(route('appareils.show', $device))->assertOk()
            ->assertSee(route('ventes.show', $sale), false)
            ->assertDontSee('200000')->assertDontSee(fcfa(200000), false);

        $this->vendeurA->revokePermissionTo('ventes.vendre');
        $this->actAs($this->vendeurA);
        $this->get(route('appareils.show', $device))->assertOk()
            ->assertDontSee(route('ventes.show', $sale), false);
    }

    public function test_appareil_reserve_renvoie_sa_vente_en_attente(): void
    {
        $sale = $this->pending();
        $device = $sale->items->first()->item;

        $this->assertSame($sale->id, $device->pendingSale()?->id);
        app(AbandonSale::class)->handle($this->vendeurA, $sale);
        $this->assertNull($device->fresh()->pendingSale());
    }
}
