<?php

namespace Tests\Feature;

use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Jobs\GenerateReportExport;
use App\Models\Device;
use App\Models\Sale;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

/**
 * Caisse, vente, troc, crédit, réparation, transfert et SAV renvoyés avec un jeton déjà utilisé (bouton Retour, double appui) : rien n'est écrit et
 * l'écran dit ce qui avait été enregistré, jamais une réussite. Même règle que SupplierReplayTest.
 */
class FormReplayTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:02:00');
        $this->setUpSales();
        $this->gerantA->givePermissionTo('caisse.sortie');
        $this->gerantB->givePermissionTo('caisse.sortie');
        foreach (CashPlace::cases() as $place) {
            $this->cashIn($this->a, $place, CashBucket::Especes, 100000);
        }
    }

    /** @return array<string, mixed> */
    private function money(int $amount, array $overrides = []): array
    {
        return $overrides + ['place' => 'tiroir', 'bucket' => 'especes', 'amount' => $amount, 'reason' => 'Monnaie', 'idempotency_key' => (string) Str::uuid()];
    }

    /** @return array<string, mixed> */
    private function basket(Device $device, array $overrides = []): array
    {
        return $overrides + [
            'customer_id' => $this->customer->id, 'warranty_days' => 30, 'discount' => 0, 'imeis' => [$device->imei],
            'payments' => [['method' => 'especes', 'amount' => 250000]], 'idempotency_key' => (string) Str::uuid(),
        ];
    }

    public function test_fichier_de_rapport(): void
    {
        $form = ['rapport' => 'caisse', 'format' => 'pdf', 'date' => '2026-12-23', 'idempotency_key' => 'k1'];
        $this->actAs($this->patron);
        Bus::fake();
        $this->assertReplayed('/rapports/fichiers', $form, ['rapport' => 'stock', 'format' => 'xlsx'] + $form,
            'Caisse du jour (PDF) : fichier demandé.', 'Caisse du jour (PDF) demandé');
        Bus::assertDispatchedTimes(GenerateReportExport::class, 1);
        $this->gerantA->givePermissionTo('rapports.voir');
        $this->actAs($this->gerantA);
        $this->post('/rapports/fichiers', $form)->assertForbidden();
    }

    /** @return array<string, mixed> */
    private function written(): array
    {
        $tables = ['sales', 'sale_items', 'payments', 'cash_movements', 'cash_collections', 'stock_movements', 'devices', 'products',
            'stock_transfers', 'stock_transfer_items', 'after_sales', 'trade_ins', 'trade_in_checks', 'device_repairs', 'activity_log',
            'credit_plans', 'installments', 'credit_payments', 'credit_allocations', 'report_exports'];

        return array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->toArray(), array_combine($tables, $tables));
    }

    /**
     * Le premier envoi réussit ; $again (même jeton, contenu différent) puis $form à l'identique n'écrivent rien et
     * annoncent $first, sans message de réussite.
     */
    private function assertReplayed(string $url, array $form, array $again, string $success, string $first): void
    {
        $response = $this->post($url, $form)->assertSessionHasNoErrors()->assertSessionHas('status', $success)->assertSessionMissing('replayed');
        $target = $response->headers->get('Location');
        $before = $this->written();
        $this->travel(5)->minutes();

        foreach ([$again, $form] as $sent) {
            $this->get($target)->assertOk(); // consomme les messages de l'envoi précédent
            $this->post($url, $sent)->assertSessionHasNoErrors()->assertRedirect($target)
                ->assertSessionMissing('status')->assertSessionMissing('warning')
                ->assertSessionHas('replayed', "Ce formulaire avait déjà servi : {$first} à 10:02. Rien de nouveau n'a été enregistré.");
            $this->assertEquals($before, $this->written());
            $this->get($target)->assertOk()->assertSee('Ce formulaire avait déjà servi')->assertDontSee($success);
        }
    }

    private function actAsPatronIn(int $shopId): void
    {
        $this->actAs($this->patron);
        $this->withSession([ShopContext::SESSION_KEY => $shopId]);
    }

    public function test_depense(): void
    {
        $this->actAs($this->gerantA);
        $form = $this->money(3000);

        $this->assertReplayed(route('caisse.expense.store'), $form, ['amount' => 9000] + $form,
            'Dépense enregistrée.', 'dépense de '.fcfa(3000).' enregistrée');
        $this->assertSame(97000, $this->drawer($this->a)['especes']);
    }

    public function test_passage_du_coffre_au_tiroir(): void
    {
        $this->actAs($this->gerantA);
        $form = $this->money(20000);

        $this->assertReplayed(route('caisse.safe-move.store'), $form, ['amount' => 5000] + $form,
            'Argent passé du coffre au tiroir.', 'passage de '.fcfa(20000).' du coffre au tiroir enregistré');
        $this->assertSame(80000, $this->safe($this->a)['especes']);
    }

    public function test_ajustement(): void
    {
        $this->actAsPatronIn($this->a->id);
        $form = $this->money(4000);

        $this->assertReplayed(route('caisse.adjust.store'), $form, ['amount' => -7000] + $form,
            'Ajustement enregistré.', 'ajustement de +'.fcfa(4000).' enregistré');
        $this->assertSame(104000, $this->drawer($this->a)['especes']);
    }

    public function test_collecte(): void
    {
        $this->actAsPatronIn($this->a->id);
        $form = ['collected' => ['especes' => '98000'], 'note' => 'Billet manquant', 'idempotency_key' => (string) Str::uuid()];

        $this->assertReplayed(route('caisse.collect.store'), $form, ['collected' => ['especes' => '50000']] + $form,
            'Collecte enregistrée : le coffre est vidé.', 'collecte de '.fcfa(98000).' enregistrée');
    }

    public function test_vente_payee(): void
    {
        [$one, $two] = [$this->deviceIn($this->a), $this->deviceIn($this->a)];
        $this->actAs($this->vendeurA);
        $form = $this->basket($one);

        $this->assertReplayed(route('ventes.store'), $form, ['imeis' => [$two->imei]] + $form,
            'Vente enregistrée.', 'vente ABG-V00001 enregistrée');

        // Le panier gardé dans le navigateur est vidé au rejeu aussi.
        $this->post(route('ventes.store'), $form)->assertSessionHas('sale_saved_shop', $this->a->id);
    }

    public function test_vente_envoyee_pour_validation(): void
    {
        $device = $this->deviceIn($this->a);
        $this->actAs($this->vendeurA);
        $form = $this->basket($device, ['discount' => 50000, 'payments' => []]);
        $next = (int) Sale::withoutGlobalScopes()->max('id');
        $this->post(route('ventes.store'), $form)->assertSessionHas('status', 'Vente envoyée pour validation.');
        $sale = Sale::withoutGlobalScopes()->where('id', '>', $next)->sole();

        $this->post(route('ventes.store'), ['discount' => 0, 'payments' => [['method' => 'especes', 'amount' => 250000]]] + $form)
            ->assertRedirect(route('ventes.show', $sale))->assertSessionMissing('status')
            ->assertSessionHas('replayed', "Ce formulaire avait déjà servi : vente en attente n° {$sale->id} envoyée pour validation à 10:02. Rien de nouveau n'a été enregistré.");
    }

    public function test_troc(): void
    {
        [$one, $two] = [$this->deviceIn($this->a, ['sale_price' => 150000]), $this->deviceIn($this->a, ['sale_price' => 150000])];
        $this->actAs($this->vendeurA);
        $form = $this->tradeData($one);

        $this->assertReplayed(route('trocs.store'), $form, ['imei' => $two->imei] + $form,
            "Troc enregistré : l'ancien téléphone est entré en stock « à réparer ».", 'troc ABG-V00001 enregistré');

        // Le brouillon gardé dans le navigateur est vidé au rejeu aussi.
        $this->followingRedirects()->post(route('trocs.store'), $form)->assertOk()->assertSee("removeItem('nonke.troc.", false);
    }

    public function test_credit(): void
    {
        [$one, $two] = [$this->creditDevice($this->a), $this->creditDevice($this->a)];
        $this->identify($this->a);
        $this->actAs($this->vendeurA);
        $form = $this->creditData($one);

        $this->assertReplayed(route('credits.store'), $form, ['imei' => $two->imei, 'deposit' => 70000] + $form,
            'Crédit préparé : imprimez le contrat et faites-le signer.', 'crédit ABG-C0001 préparé');

        // Le brouillon gardé dans le navigateur est vidé au rejeu aussi.
        $this->followingRedirects()->post(route('credits.store'), $form)->assertOk()->assertSee("removeItem('nonke.credit.", false);
    }

    public function test_paiement_d_echeance(): void
    {
        $this->travelTo('2026-12-20 10:02:00');
        $plan = $this->credit($this->a);
        $this->travelTo('2026-12-24 10:02:00');
        $form = ['amount' => 30000, 'payments' => $this->cash(30000), 'idempotency_key' => (string) Str::uuid()];

        $this->assertReplayed(route('credits.pay', $plan), $form, ['amount' => 1000, 'payments' => $this->cash(1000)] + $form,
            'Paiement de '.fcfa(30000).' enregistré, reçu ABG-E00001. Reste à payer : '.fcfa(60000).'.', 'paiement de '.fcfa(30000).' enregistré, reçu ABG-E00001');
    }

    public function test_jeton_de_credit_d_une_autre_boutique(): void
    {
        $this->travelTo('2026-12-20 10:02:00');
        $planB = $this->credit($this->b);
        $inB = $this->creditDevice($this->b);
        $this->actAs($this->patron);
        $planA = $this->credit($this->a);
        $credit = $this->creditData($this->creditDevice($this->a));
        $payment = ['amount' => 30000, 'payments' => $this->cash(30000), 'idempotency_key' => (string) Str::uuid()];
        $this->travelTo('2026-12-24 10:02:00');
        $this->post(route('credits.store'), $credit)->assertSessionHasNoErrors();
        $this->post(route('credits.pay', $planA), $payment)->assertSessionHasNoErrors();
        $before = $this->written();
        $this->flushSession();

        $this->actAs($this->vendeurB);
        $this->post(route('credits.store'), ['imei' => $inB->imei] + $credit)->assertForbidden();
        $this->post(route('credits.pay', $planB), $payment)->assertForbidden();
        $this->assertEquals($before, $this->written());
    }

    public function test_reparation(): void
    {
        $this->gerantA->givePermissionTo('reparations.saisir_cout');
        $device = $this->deviceIn($this->a, ['status' => 'a_reparer']);
        $this->actAs($this->gerantA);
        $form = ['cost' => 7000, 'place' => 'tiroir', 'bucket' => 'especes', 'idempotency_key' => (string) Str::uuid()];

        $this->assertReplayed(route('appareils.reparation', $device), $form, ['cost' => 9000] + $form,
            "Réparation terminée : l'appareil est prêt à vendre.", "réparation de l'IMEI {$device->imei} terminée, ".fcfa(7000).',');
        $this->assertSame(93000, $this->drawer($this->a)['especes']);
    }

    public function test_transfert(): void
    {
        [$one, $two] = [$this->deviceIn($this->a), $this->deviceIn($this->a)];
        $this->actAs($this->gerantA);
        $form = ['to_shop_id' => $this->b->id, 'imeis' => [$one->imei], 'idempotency_key' => (string) Str::uuid()];

        $this->assertReplayed(route('transferts.store'), $form, ['imeis' => [$two->imei]] + $form,
            'Transfert envoyé.', 'transfert ABG-T0001 envoyé');

        // Le brouillon gardé dans le navigateur est vidé au rejeu aussi.
        $this->followingRedirects()->post(route('transferts.store'), $form)->assertOk()->assertSee("removeItem('nonke.transfert.", false);
    }

    public function test_sav(): void
    {
        $device = $this->deviceIn($this->a);
        $this->sell(['warranty_days' => 30, 'imeis' => [$device->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]]);
        $form = ['imei' => $device->imei, 'reason' => 'Ne charge plus', 'idempotency_key' => (string) Str::uuid()];

        // Même un IMEI inconnu : le formulaire a déjà servi.
        $this->assertReplayed(route('sav.store'), $form, ['imei' => '490154203237518', 'reason' => 'Écran noir'] + $form,
            'SAV ABG-S0001 ouvert.', 'SAV ABG-S0001 ouvert');
    }

    /** Un jeton d'une autre boutique est refusé, sans rien montrer d'elle. */
    public function test_jeton_d_une_autre_boutique(): void
    {
        [$sold, $sent] = [$this->deviceIn($this->a), $this->deviceIn($this->a)];
        [$inB, $soldInB] = [$this->deviceIn($this->b), $this->deviceIn($this->b)];
        [$broken, $brokenB] = [$this->deviceIn($this->a, ['status' => 'a_reparer']), $this->deviceIn($this->b, ['status' => 'a_reparer'])];
        $trade = $this->tradeData($this->deviceIn($this->a, ['sale_price' => 150000]));
        $this->sell(['warranty_days' => 30, 'imeis' => [$soldInB->imei], 'payments' => [['method' => 'especes', 'amount' => 250000]]], $this->vendeurB);
        $expense = $this->money(3000);
        $move = $this->money(20000);
        $sale = $this->basket($sold);
        $transfer = ['to_shop_id' => $this->b->id, 'imeis' => [$sent->imei], 'idempotency_key' => (string) Str::uuid()];
        $afterSale = ['imei' => $sold->imei, 'reason' => 'Ne charge plus', 'idempotency_key' => (string) Str::uuid()];

        $repair = ['cost' => 7000, 'place' => 'tiroir', 'bucket' => 'especes', 'idempotency_key' => (string) Str::uuid()];

        $this->actAs($this->gerantA);
        foreach ([$this->gerantA, $this->gerantB] as $gerant) {
            $gerant->givePermissionTo('ventes.vendre', 'reparations.saisir_cout');
        }
        foreach ([['caisse.expense.store', $expense], ['caisse.safe-move.store', $move], ['ventes.store', $sale], ['transferts.store', $transfer], ['sav.store', $afterSale], ['trocs.store', $trade]] as [$route, $form]) {
            $this->post(route($route), $form)->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->post(route('appareils.reparation', $broken), $repair)->assertSessionHasNoErrors()->assertRedirect();
        $before = $this->written();
        $this->flushSession();

        $this->actAs($this->gerantB);
        foreach ([
            ['caisse.expense.store', $expense],
            ['caisse.safe-move.store', $move],
            ['ventes.store', ['imeis' => [$inB->imei]] + $sale],
            // La boutique B reçoit ce transfert : elle peut le voir, pas rejouer le formulaire de A.
            ['transferts.store', ['to_shop_id' => $this->a->id, 'imeis' => [$inB->imei]] + $transfer],
            ['sav.store', ['imei' => $soldInB->imei] + $afterSale],
            ['trocs.store', ['imei' => $inB->imei] + $trade],
            [['appareils.reparation', $brokenB], $repair],
        ] as [$route, $form]) {
            $this->post(is_array($route) ? route(...$route) : route($route), $form)->assertForbidden()->assertDontSee('ABG-')
                ->assertSessionMissing('status')->assertSessionMissing('replayed');
        }
        $this->assertEquals($before, $this->written());
    }

    /** Le patron qui a changé de boutique entre-temps : la boutique est nommée, et aucune fiche introuvable. */
    public function test_patron_qui_consulte_une_autre_boutique(): void
    {
        $device = $this->deviceIn($this->a);
        $expense = $this->money(3000);
        $sale = $this->basket($device);
        $this->actAsPatronIn($this->a->id);
        $this->post(route('caisse.expense.store'), $expense)->assertSessionHasNoErrors();
        $this->post(route('ventes.store'), $sale)->assertSessionHasNoErrors();

        $this->actAsPatronIn($this->b->id);
        $name = $this->a->displayName();
        $this->post(route('caisse.expense.store'), $expense)->assertRedirect(route('caisse.index'))
            ->assertSessionHas('replayed', fn (string $message) => str_contains($message, 'enregistrée (boutique '.$name.') à 10:02.'));
        $this->followingRedirects()->post(route('ventes.store'), $sale)->assertOk()
            ->assertSee('Ce formulaire avait déjà servi : vente ABG-V00001 enregistrée (boutique '.$name.')');
    }
}
