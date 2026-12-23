<?php

namespace Tests\Feature;

use App\Actions\Suppliers\AnswerSupplierReturnLine;
use App\Actions\Suppliers\CancelSupplierPayment;
use App\Actions\Suppliers\CorrectSupplierAccount;
use App\Actions\Suppliers\RefundSupplierCredit;
use App\Enums\CashBucket;
use App\Enums\DeviceStatus;
use App\Enums\SupplierPaymentSource;
use App\Enums\SupplierReturnOutcome;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\User;
use App\Support\ActivityPresenter;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSupplierReturns;
use Tests\TestCase;

class ActivityLogScreenTest extends TestCase
{
    use BuildsSupplierReturns, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierReturns();
    }

    private function logAs(User $user, string $description, string $date): void
    {
        $this->actingAs($user);
        activity('test')->log($description);
        Activity::latest('id')->first()->forceFill(['created_at' => $date])->saveQuietly();
    }

    public function test_le_patron_voit_le_journal_pagine_et_filtre_par_date(): void
    {
        $this->logAs(User::factory()->vendeur($this->a)->create(), 'Action du 10 décembre', '2026-12-10 09:00:00');
        $this->logAs(User::factory()->vendeur($this->a)->create(), 'Action du 15 décembre', '2026-12-15 09:00:00');

        $this->actingAs($this->patron)->get('/journal')
            ->assertOk()->assertSee('Action du 10 décembre')->assertSee('Action du 15 décembre');

        $this->get('/journal?du=2026-12-12&au=2026-12-31')
            ->assertOk()->assertSee('Action du 15 décembre')->assertDontSee('Action du 10 décembre');
    }

    public function test_le_journal_est_pagine_par_25(): void
    {
        $vendeur = User::factory()->vendeur($this->a)->create();
        $this->actingAs($vendeur);
        for ($i = 1; $i <= 30; $i++) {
            activity('test')->log("Ligne $i");
        }

        $this->actingAs($this->patron)->get('/journal')
            ->assertOk()->assertSee('Ligne 30')->assertDontSee('Ligne 5<', false);
        $this->get('/journal?page=2')->assertOk()->assertSee('Ligne 5');
    }

    public function test_le_filtre_boutique_suit_le_selecteur(): void
    {
        $this->logAs(User::factory()->vendeur($this->a)->create(), 'Action dans A', '2026-12-15 09:00:00');
        $this->logAs(User::factory()->vendeur($this->b)->create(), 'Action dans B', '2026-12-15 10:00:00');

        $this->actingAs($this->patron);
        app(ShopContext::class)->select($this->a->id);

        $this->get('/journal')->assertOk()->assertSee('Action dans A')->assertDontSee('Action dans B');
    }

    public function test_le_journal_affiche_les_changements_avant_apres(): void
    {
        $this->actingAs($this->patron);
        $this->a->update(['address' => 'Nouvelle adresse du marché']);

        $this->get('/journal')->assertOk()
            ->assertSee('Adresse')
            ->assertSee('Quartier Commerce')
            ->assertSee('Nouvelle adresse du marché');
    }

    public function test_un_gerant_et_un_vendeur_recoivent_403(): void
    {
        foreach ([User::factory()->gerant($this->a)->create(), User::factory()->vendeur($this->a)->create()] as $user) {
            $this->actingAs($user)->get('/journal')->assertForbidden();
        }
    }

    /** Texte du journal « fournisseur » lu par le patron, espaces réduits. */
    private function supplierLog(): string
    {
        $this->actAs($this->patron);
        $html = $this->get('/journal?log_name=fournisseur')->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<ol.*</ol>~s', $html, $list));

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags($list[0]), ENT_QUOTES)));
    }

    /** Ces textes sont affichés, et aucune clé ni valeur brute. */
    private function assertLogShows(array $texts): void
    {
        $log = $this->supplierLog();
        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $log);
        }
        $this->assertStringNotContainsString('— 23/12', $log); // pas de tiret sans nom derrière
        $this->assertDoesNotMatchRegularExpression('/[a-z]+_[a-z_]+|\d{4}-\d\d-\d\d|\b(especes|repare|refuse|scrapped|imei|outcome)\b/', $log);
    }

    public function test_journal_fournisseur_compte(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $purchase = $this->purchaseOf($this->grossiste, 100000, ['invoice_number' => 'F-014']);
        $payment = $this->payOutside($purchase, 60000);
        app(CancelSupplierPayment::class)->handle($this->patron, $payment, 'Saisi deux fois');
        $this->payOutside($purchase, 100000);
        app(CorrectSupplierAccount::class)->handle($this->patron, $purchase, -15000, 'Remise accordée', (string) Str::uuid());
        app(RefundSupplierCredit::class)->handle($this->patron, $this->grossiste, $this->a->id, SupplierPaymentSource::HorsCaisse, null,
            CashBucket::Especes, 5000, null, null, 'Rendu en main propre', (string) Str::uuid());

        $this->assertLogShows([
            'Fournisseur payé', 'Source : Hors caisse Moyen : Espèces Montant : 60 000 FCFA Date du paiement : 23/12/2026',
            'Solde du compte : 100 000 FCFA → 40 000 FCFA',
            'Paiement annulé', 'Motif : Saisi deux fois', '40 000 FCFA → 100 000 FCFA',
            'Compte corrigé', 'Facture : F-014', 'Montant : -15 000 FCFA', 'Motif : Remise accordée', '0 FCFA → -15 000 FCFA',
            'Avoir remboursé', 'Montant : 5 000 FCFA', 'Note : Rendu en main propre', '-15 000 FCFA → -10 000 FCFA',
        ]);
    }

    public function test_journal_fournisseur_retours(): void
    {
        [$credited, $replaced, $cancelled] = [$this->boughtDevice(cost: 90000), $this->boughtDevice(), $this->boughtDevice()];
        $repaired = $this->boughtDevice(['status' => DeviceStatus::AReparer, 'repair_cost' => 5000]);
        [$purchase, $product] = $this->boughtAccessory(Accessory::factory()->create(['name' => 'Chargeur rapide']), 10, 1500);

        $this->cancel($this->sendBack([$cancelled->imei]));
        $return = $this->sendBack([$credited->imei, $replaced->imei, $repaired->imei], [['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 5]]);
        $lines = $return->lines()->orderBy('id')->get();
        $answer = fn (int $i, SupplierReturnOutcome $outcome, array $data = []) => app(AnswerSupplierReturnLine::class)
            ->handle($this->gerantA, $lines[$i], $outcome, $data + ['idempotency_key' => (string) Str::uuid()]);
        $answer(0, SupplierReturnOutcome::Avoir, ['credit_amount' => 80000]);
        $answer(1, SupplierReturnOutcome::Remplacement, ['imei' => '359999999999999', 'condition' => 'neuf']);
        $answer(2, SupplierReturnOutcome::Repare, ['repair_fee' => 15000]);
        $answer(3, SupplierReturnOutcome::Refuse, ['quantity' => 2]);
        $answer(3, SupplierReturnOutcome::Refuse, ['scrapped' => true, 'note' => 'Brûlés']);

        $this->assertLogShows([
            'Retour envoyé', 'Retour : ABG-R0002', 'Motif : Écran défectueux',
            "IMEI {$credited->imei} : En stock → Chez le fournisseur", "IMEI {$repaired->imei} : À réparer → Chez le fournisseur",
            'Chargeur rapide × 5 : 10 en stock → 5 en stock',
            'Retour annulé', 'Retour : ABG-R0001', "IMEI {$cancelled->imei} : Chez le fournisseur → En stock",
            'Réponse du fournisseur : Avoir', "IMEI {$credited->imei} : Chez le fournisseur → Rendu au fournisseur", 'Montant : 80 000 FCFA',
            'Réponse du fournisseur : Remplacement', 'Remplaçant : IMEI 359999999999999 · Neuf',
            'Réponse du fournisseur : Réparé', "IMEI {$repaired->imei} : Chez le fournisseur → Prêt à vendre", 'Coût de réparation : 5 000 FCFA → 20 000 FCFA',
            'Réponse du fournisseur : Refusé', 'Chargeur rapide × 2 : 5 en stock → 7 en stock',
            'Chargeur rapide × 3 : 7 en stock', 'Pièces jetées : Oui', 'Note : Brûlés',
        ]);
    }

    public function test_journal_fournisseur_fiche(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $this->actAs($this->patron);
        $this->grossiste->update(['phone' => '0707070707', 'payment_terms_days' => 30]);
        $this->grossiste->update(['archived_at' => now()]);

        $this->assertLogShows(['Fournisseurs : Création', 'Fournisseurs : Modification — Grossiste Adjamé',
            'Téléphone :', '07 07 07 07 07', 'Délai de paiement (jours) :', '→ 30', 'Archivé le : 23/12/2026 10:00']);
    }

    /** Un inventaire avec un appareil sorti ou non vérifié : pas de code d'écart brut. */
    public function test_journal_inventaire_ecarts_lisibles(): void
    {
        $rows = ActivityPresenter::changes('inventaire', ['gaps' => ['sorti' => 2, 'non_verifie' => 1]]);

        $this->assertSame('2 sortis sans effet, 1 non vérifié', $rows[0]['new']);
    }
}
