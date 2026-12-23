<?php

namespace Tests\Feature;

use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierEntryType;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Support\ShopContext;
use App\Support\SupplierAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

/** Écrans du compte fournisseur : liste, fiche, paiement, annulation, avoir remboursé, correction. */
class SupplierScreenTest extends TestCase
{
    use BuildsSuppliers, RefreshDatabase;

    private Supplier $grossiste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
        $this->gerantA->givePermissionTo('fournisseurs.payer');
        $this->grossiste = $this->supplier(['name' => 'Grossiste Adjamé', 'phone' => '0707123456', 'payment_terms_days' => 30]);
    }

    private function creditNote(int $amount, ?Shop $shop = null): void
    {
        $shop ??= $this->a;
        $this->actAs($this->patron);
        DB::transaction(function () use ($amount, $shop) {
            Shop::whereKey($shop->id)->lockForUpdate()->firstOrFail();
            SupplierAccount::creditEntry($shop->id, $this->grossiste->id, SupplierEntryType::Avoir, -$amount, $this->grossiste, $this->patron);
        });
    }

    /** @return array<string, mixed> */
    private function form(int|string $amount, array $overrides = []): array
    {
        return $overrides + ['place' => 'tiroir', 'bucket' => 'especes', 'amount' => $amount, 'idempotency_key' => (string) Str::uuid()];
    }

    private function payUrl(string $query = ''): string
    {
        return route('fournisseurs.paiements.create', $this->grossiste).$query;
    }

    private function postPayment(array $form)
    {
        return $this->from($this->payUrl())->post(route('fournisseurs.paiements.store', $this->grossiste), $form);
    }

    /** Texte visible : sans scripts ni balises. */
    private function text(string $url): string
    {
        return strip_tags(preg_replace('/<script.*?<\/script>/s', '', $this->get($url)->assertOk()->getContent()));
    }

    public function test_liste_solde_et_retard(): void
    {
        $late = $this->supplier(['name' => 'Zed Mobile']);
        $credited = $this->supplier(['name' => 'Bingerville']);
        $this->purchaseOf($this->grossiste, 415000);
        $this->purchaseOf($this->grossiste, 50000, ['shop_id' => $this->b->id]);
        $this->purchaseOf($late, 115000, ['purchased_on' => '2026-12-01', 'due_on' => '2026-12-22']);
        DB::transaction(fn () => SupplierAccount::creditEntry($this->b->id, $credited->id, SupplierEntryType::Avoir, -33000, $credited, $this->patron));
        $names = fn (string $query) => $this->get('/fournisseurs'.$query)->assertOk()->viewData('suppliers')->pluck('name')->all();

        $this->actAs($this->gerantA);
        $this->get('/fournisseurs')->assertOk()->assertSee(fcfa(415000))->assertSee(fcfa(115000))->assertSee('En retard')
            ->assertDontSee(fcfa(465000))->assertDontSee(fcfa(50000))->assertDontSee(fcfa(33000));
        $this->assertSame(['Bingerville', 'Grossiste Adjamé', 'Zed Mobile'], $names(''));
        $this->assertSame(['Grossiste Adjamé', 'Zed Mobile', 'Bingerville'], $names('?tri=solde'));
        $this->assertSame(['Zed Mobile', 'Grossiste Adjamé', 'Bingerville'], $names('?tri=retard'));

        // Patron en vue « toutes » : total du réseau ; un avoir et une dette de deux boutiques ne se compensent pas.
        $this->creditNote(20000, $this->b);
        $this->creditNote(60000, $this->b);
        $this->actAs($this->patron);
        $this->get('/fournisseurs')->assertSee(fcfa(415000))->assertSee(fcfa(30000))->assertSee(fcfa(33000));
        session([ShopContext::SESSION_KEY => $this->b->id]);
        $this->get('/fournisseurs')->assertDontSee(fcfa(415000))->assertDontSee(fcfa(115000))->assertSee(fcfa(33000));
    }

    public function test_liste_nombre_de_requetes_constant(): void
    {
        $count = function (): int {
            $this->actAs($this->patron);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/fournisseurs?tri=solde')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 2) as $i) {
            $this->purchaseOf($this->supplier(), 100000);
        }
        $few = $count();
        foreach (range(1, 22) as $i) {
            $this->purchaseOf($this->supplier(), 100000);
        }
        $this->assertSame(25, Supplier::count());
        $this->assertSame($few, $count());
    }

    public function test_montants_caches(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 123457, ['invoice_number' => 'F-001', 'purchased_on' => '2026-12-01', 'due_on' => '2026-12-22']);
        $payment = $this->payOutside($purchase, 23457);
        $credited = $this->supplier(['name' => 'Bingerville']);
        DB::transaction(fn () => SupplierAccount::creditEntry($this->a->id, $credited->id, SupplierEntryType::Avoir, -33333, $credited, $this->patron));
        // Il achète, gère les fiches et renvoie : il voit les fournisseurs, jamais les montants.
        $this->gerantA->revokePermissionTo('fournisseurs.payer');
        $this->gerantA->givePermissionTo('stock.acheter', 'fournisseurs.gerer');

        $this->actAs($this->gerantA);
        $pages = [
            '/fournisseurs', '/fournisseurs?tri=retard', route('fournisseurs.show', $this->grossiste), route('fournisseurs.show', $credited),
            route('arrivages.show', $purchase), route('arrivages.index'), route('arrivages.create'),
        ];
        foreach ($pages as $page) {
            $html = $this->get($page)->assertOk()->getContent();
            $hidden = ['123457', '23457', '100000', '33333', fcfa(123457), fcfa(23457), fcfa(100000), fcfa(33333), 'En retard', 'en retard',
                'Reste dû', 'Soldé', 'Payée en partie', '22/12/2026', route('paiements-fournisseur.show', $payment)];
            foreach ($hidden as $text) {
                $this->assertStringNotContainsString($text, $html, "{$page} : {$text}");
            }
        }
        $this->get(route('fournisseurs.show', $this->grossiste))->assertSee('F-001');

        $this->get(route('paiements-fournisseur.show', $payment))->assertForbidden();
        $this->get($this->payUrl())->assertForbidden();
        $this->get(route('fournisseurs.avoir.create', $credited))->assertForbidden();
        $this->post(route('fournisseurs.paiements.store', $this->grossiste), $this->form(1000))->assertForbidden();
        $this->post(route('fournisseurs.avoir.store', $credited), $this->form(1000))->assertForbidden();
        $this->assertSame(1, SupplierPayment::withoutGlobalScopes()->count());

        $this->actAs($this->vendeurA);
        $this->get(route('paiements-fournisseur.show', $payment))->assertForbidden();
        $this->get(route('arrivages.show', $purchase))->assertOk()->assertDontSee(route('fournisseurs.show', $this->grossiste));
    }

    public function test_payer_voit_le_reste_pas_les_prix_ligne(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 200000);
        $this->payOutside($purchase, 50000);
        $this->purchaseOf($this->grossiste, 7000);

        $this->actAs($this->gerantA);
        $this->get(route('arrivages.show', $purchase))->assertOk()->assertSee('Payée en partie')->assertSee(fcfa(150000))->assertDontSee('achat '.fcfa(200000));
        $this->get(route('fournisseurs.show', $this->grossiste))->assertOk()->assertSee(fcfa(157000))->assertSee(fcfa(50000));

        $this->gerantA->givePermissionTo('marges.voir');
        $this->actAs($this->gerantA->fresh());
        $this->get(route('arrivages.show', $purchase))->assertSee('achat '.fcfa(200000));
    }

    public function test_cloisonnement(): void
    {
        $this->purchaseOf($this->grossiste, 100000, ['invoice_number' => 'F-A']);
        $other = $this->purchaseOf($this->grossiste, 77000, ['shop_id' => $this->b->id, 'invoice_number' => 'F-B']);
        $payment = $this->payOutside($other, 11000);

        $this->actAs($this->gerantA);
        $this->get(route('arrivages.show', $other))->assertNotFound();
        $this->get(route('paiements-fournisseur.show', $payment))->assertNotFound();
        $this->get(route('fournisseurs.show', $this->grossiste))->assertOk()->assertSee('F-A')->assertSee(fcfa(100000))
            ->assertDontSee('F-B')->assertDontSee(fcfa(66000))->assertDontSee(fcfa(166000))->assertDontSee(fcfa(11000))->assertDontSee($this->b->displayName());
        $this->get($this->payUrl("?boutique={$this->b->id}&facture={$other->id}"))->assertOk()->assertDontSee('F-B')->assertDontSee('66000');

        // La boutique envoyée par un gérant est ignorée, la facture d'une autre boutique refusée.
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 100000);
        $this->postPayment($this->form(1000, ['shop_id' => $this->b->id, 'purchase_id' => $other->id]))->assertSessionHasErrors('purchase_id');
        $this->postPayment($this->form(1000, ['shop_id' => $this->b->id]))->assertSessionHasNoErrors();
        $this->assertSame([99000, 66000], [SupplierAccount::balance($this->grossiste->id, $this->a->id), SupplierAccount::balance($this->grossiste->id, $this->b->id)]);

        // Patron : un solde par boutique, puis celui de la boutique consultée.
        $this->actAs($this->patron);
        $this->get(route('fournisseurs.show', $this->grossiste))->assertSee(fcfa(99000))->assertSee(fcfa(66000))
            ->assertSee($this->a->displayName())->assertSee($this->b->displayName())->assertDontSee(fcfa(165000));
        session([ShopContext::SESSION_KEY => $this->b->id]);
        $this->get(route('fournisseurs.show', $this->grossiste))->assertSee(fcfa(66000))->assertDontSee(fcfa(99000));
        $this->assertAccountsHold();
    }

    public function test_payer_depuis_l_ecran(): void
    {
        $later = $this->purchaseOf($this->grossiste, 150000, ['due_on' => '2027-01-14', 'invoice_number' => 'F-014']);
        $first = $this->purchaseOf($this->grossiste, 115000, ['due_on' => '2026-12-24', 'invoice_number' => 'F-001']);
        $elsewhere = $this->purchaseOf($this->grossiste, 9000, ['shop_id' => $this->b->id]);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 300000);

        // Montant proposé = reste dû du compte ; factures ouvertes dans l'ordre où elles se règlent.
        $this->actAs($this->gerantA);
        $page = $this->get($this->payUrl())->assertOk()->assertDontSee('value="hors_caisse"', false)->assertDontSee('name="shop_id"', false);
        $account = $page->viewData('accounts')[0];
        $this->assertSame([265000, [$first->id, $later->id]], [$account['amount'], array_column($account['purchases'], 'id')]);
        $page->assertSee('"amount":265000', false);

        $this->postPayment($this->form('200000', ['note' => 'Acompte']))->assertRedirect(route('fournisseurs.show', $this->grossiste));
        $this->assertSame([0, 65000], [$first->remaining(), $later->remaining()]);
        $this->postPayment($this->form('5000', ['purchase_id' => $later->id]))->assertSessionHasNoErrors();
        $this->assertSame(60000, $later->remaining());

        // Patron en vue « toutes » : il choisit la boutique.
        $this->actAs($this->patron);
        $this->get($this->payUrl())->assertOk()->assertSee('name="shop_id"', false)->assertSee('value="hors_caisse"', false);
        $this->postPayment($this->form('1000', ['place' => 'hors_caisse']))->assertSessionHasErrors('shop_id');
        $this->postPayment($this->form('1000', ['place' => 'hors_caisse', 'shop_id' => 999999]))->assertSessionHasErrors('shop_id');
        $this->postPayment($this->form('9000', ['place' => 'hors_caisse', 'shop_id' => $this->b->id, 'paid_on' => '2026-12-20']))->assertSessionHasNoErrors();
        $this->assertSame(0, $elsewhere->remaining());
        $this->assertSame('2026-12-20', SupplierPayment::withoutGlobalScopes()->latest('id')->first()->paid_on->toDateString());
        $this->assertAccountsHold();
    }

    public function test_un_double_envoi_ne_paie_qu_une_fois(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $form = $this->form(40000, ['place' => 'hors_caisse', 'shop_id' => $this->a->id]);
        $this->actAs($this->patron);

        $this->postPayment($form)->assertSessionHasNoErrors();
        $this->postPayment($form)->assertSessionHasNoErrors();

        $this->assertSame(60000, $purchase->remaining());
    }

    public function test_erreur_rendue_sur_le_champ(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $form = $this->form('40000', ['note' => 'Acompte de décembre']);

        $this->actAs($this->gerantA);
        $this->from($this->payUrl())->followingRedirects()->post(route('fournisseurs.paiements.store', $this->grossiste), $form)->assertOk()
            ->assertSee('Acompte de décembre')->assertSee('"amount":"40000"', false)->assertSee($form['idempotency_key'])
            ->assertSee('id="f-amount-error"', false);
        $this->assertSame(0, SupplierPayment::withoutGlobalScopes()->count());

        $this->postPayment($this->form('1000', ['bucket' => 'wave']))->assertSessionHasErrors('reference');
        $this->postPayment($this->form('1000', ['place' => 'hors_caisse']))->assertSessionHasErrors('place');
        $this->postPayment($this->form('0'))->assertSessionHasErrors('amount');
        $this->gerantA->revokePermissionTo('caisse.coffre');
        $this->actAs($this->gerantA->fresh());
        $this->postPayment($this->form('1000', ['place' => 'coffre']))->assertSessionHasErrors('place');
        $this->assertSame(0, SupplierPayment::withoutGlobalScopes()->count());
    }

    /** Page rendue après un envoi refusé, comme dans le navigateur. */
    private function refused(array $form, string $screen = 'paiements')
    {
        return $this->from(route("fournisseurs.{$screen}.create", $this->grossiste))->followingRedirects()
            ->post(route("fournisseurs.{$screen}.store", $this->grossiste), $form)->assertOk();
    }

    /** Boutique, facture et montant que le formulaire propose de renvoyer. */
    private function assertProposes(array $expected, $page): void
    {
        $config = $page->viewData('config');
        $this->assertSame($expected, [$config['shop'], $config['purchase'], $config['amount']]);
    }

    public function test_boutique_soldee_entre_temps_n_est_pas_remplacee(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $chosen = $this->purchaseOf($this->grossiste, 80000, ['shop_id' => $this->b->id]);
        $this->payOutside($chosen, 80000);
        $this->actAs($this->patron);

        $page = $this->refused($this->form('80000', ['shop_id' => $this->b->id, 'purchase_id' => $chosen->id]));

        $this->assertProposes(['', '', ''], $page);
        $page->assertSee('Reste à payer : '.fcfa(0).'.')->assertSee('Le compte de la boutique choisie est déjà soldé')->assertDontSee('value="80000"', false);
        $this->assertSame(1, SupplierPayment::withoutGlobalScopes()->count());

        // Sans saisie précédente, la seule boutique qui doit reste proposée, avec son montant.
        $this->assertProposes([$this->a->id, '', null], $this->get($this->payUrl())->assertDontSee('déjà soldé'));
    }

    public function test_facture_choisie_soldee_entre_temps_n_est_pas_remplacee(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $chosen = $this->purchaseOf($this->grossiste, 80000);
        $this->payOutside($chosen, 80000);

        foreach ([$this->patron, $this->gerantA] as $user) {
            $this->actAs($user);
            $page = $this->refused($this->form('80000', ['shop_id' => $this->a->id, 'purchase_id' => $chosen->id]));

            $this->assertProposes([$this->a->id, '', ''], $page);
            $page->assertSee('Reste à payer : '.fcfa(0).'.')->assertSee('La facture choisie est déjà soldée')->assertDontSee('value="80000"', false);
        }
        $this->assertSame(1, SupplierPayment::withoutGlobalScopes()->count());
    }

    public function test_boutique_consultee_changee_ne_change_pas_la_boutique_a_payer(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $this->purchaseOf($this->grossiste, 80000, ['shop_id' => $this->b->id]);
        $this->actAs($this->patron);
        session([ShopContext::SESSION_KEY => $this->a->id]);

        // Formulaire ouvert pour B, envoyé alors que A est consultée.
        $page = $this->refused($this->form('90000', ['shop_id' => $this->b->id]));

        $this->assertProposes(['', '', ''], $page);
        $page->assertSee('Reste à payer : '.fcfa(80000).'.')->assertSee("n'est plus proposé");
        $this->assertSame(0, SupplierPayment::withoutGlobalScopes()->count());
    }

    public function test_avoir_utilise_entre_temps_ne_passe_pas_a_une_autre_boutique(): void
    {
        $this->creditNote(50000);
        $this->actAs($this->patron);

        $page = $this->refused($this->form('30000', ['shop_id' => $this->b->id]), 'avoir');

        $this->assertProposes(['', '', ''], $page);
        $page->assertSee('Avoir disponible : '.fcfa(0).'.')->assertSee("L'avoir de la boutique choisie est déjà utilisé");
        $this->assertSame(0, SupplierPayment::withoutGlobalScopes()->count());
        $this->assertSame(50000, SupplierAccount::credit($this->a->id, $this->grossiste->id));
    }

    public function test_saisie_refusee_gardee_si_tout_est_encore_disponible(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $chosen = $this->purchaseOf($this->grossiste, 80000, ['shop_id' => $this->b->id]);
        $this->creditNote(50000, $this->a);
        $this->actAs($this->patron);

        $page = $this->refused($this->form('90000', ['shop_id' => $this->b->id, 'purchase_id' => $chosen->id]));
        $this->assertProposes([$this->b->id, $chosen->id, '90000'], $page);
        $page->assertDontSee('choisissez à nouveau');

        // Boutique oubliée : la seule qui reste n'est pas choisie d'office, le montant tapé est gardé.
        $this->payOutside($chosen, 80000);
        $this->actAs($this->patron);
        $this->assertProposes(['', '', '1000'], $this->refused($this->form('1000'))->assertSee('Choisissez la boutique.'));
    }

    public function test_facture_soldee_entre_temps_montre_le_refus(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->payOutside($purchase, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 100000);
        $refusal = 'Reste à payer : '.fcfa(0).'.';

        $this->actAs($this->gerantA);
        $url = route('arrivages.show', $purchase);
        $this->from($url)->followingRedirects()->post(route('arrivages.pay', $purchase), $this->form(100000))
            ->assertOk()->assertSee($refusal)->assertDontSee('Payer le fournisseur');
        $this->from($this->payUrl())->followingRedirects()->post(route('fournisseurs.paiements.store', $this->grossiste), $this->form(100000))
            ->assertOk()->assertSee($refusal)->assertSee('Rien à payer');
        $this->assertSame(1, SupplierPayment::withoutGlobalScopes()->count());
    }

    public function test_fiche_paiement_et_annulation(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000, ['invoice_number' => 'F-001']);
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Especes, 60000);
        $this->actAs($this->gerantA);
        $this->postPayment($this->form(60000, ['place' => 'coffre']))->assertSessionHasNoErrors();
        $payment = SupplierPayment::withoutGlobalScopes()->sole();
        $url = route('paiements-fournisseur.show', $payment);
        $cancel = route('paiements-fournisseur.cancel', $payment);

        $this->get($url)->assertOk()->assertSee(fcfa(60000))->assertSee('Coffre')->assertSee('F-001')->assertSee($this->gerantA->name)
            ->assertDontSee('Annuler ce paiement');
        $this->patch($cancel, ['reason' => 'Erreur', 'place' => 'coffre'])->assertForbidden();

        $this->actAs($this->patron);
        $this->get($url)->assertOk()->assertSee('Annuler ce paiement');
        $this->from($url)->patch($cancel, ['reason' => '', 'place' => 'coffre'])->assertSessionHasErrors('reason');
        $this->from($url)->patch($cancel, ['reason' => 'Saisi deux fois', 'place' => 'tiroir'])->assertRedirect($url)->assertSessionHasNoErrors();

        $cancellation = SupplierPayment::withoutGlobalScopes()->where('cancels_id', $payment->id)->sole();
        $this->assertSame([60000, 0], [$this->drawer($this->a)['especes'], $this->safe($this->a)['especes']]);
        $this->get($url)->assertSee('Paiement annulé')->assertSee(route('paiements-fournisseur.show', $cancellation))->assertDontSee('Annuler ce paiement');
        $this->get(route('paiements-fournisseur.show', $cancellation))->assertOk()->assertSee('Saisi deux fois')->assertSee($url)->assertDontSee('Annuler ce paiement');

        // Second envoi : refusé, et le message se voit alors que le formulaire a disparu.
        $this->from($url)->followingRedirects()->patch($cancel, ['reason' => 'Saisi deux fois', 'place' => 'tiroir'])
            ->assertOk()->assertSee('Ce paiement est déjà annulé ou ne peut pas être annulé.');
        $this->assertSame(100000, $purchase->remaining());
        $this->get(route('fournisseurs.show', $this->grossiste))->assertSee('annulé');
        $this->assertAccountsHold();
    }

    public function test_avoir_rembourse_depuis_l_ecran(): void
    {
        $this->creditNote(50000);
        $refund = route('fournisseurs.avoir.create', $this->grossiste);
        $store = route('fournisseurs.avoir.store', $this->grossiste);

        $this->actAs($this->gerantA);
        $this->get(route('fournisseurs.show', $this->grossiste))->assertSee(fcfa(50000))->assertSee($refund);
        $this->get($refund)->assertOk()->assertSee('"amount":50000', false);
        $this->from($refund)->post($store, $this->form(60000))->assertSessionHasErrors(['amount' => 'Avoir disponible : '.fcfa(50000).'.']);
        $this->from($refund)->post($store, $this->form(50000))->assertRedirect(route('fournisseurs.show', $this->grossiste))->assertSessionHasNoErrors();
        $this->assertSame([50000, 0], [$this->drawer($this->a)['especes'], SupplierAccount::credit($this->a->id, $this->grossiste->id)]);
        $this->get($refund)->assertOk()->assertSee('Aucun avoir');

        // L'annulation reprend l'argent dans la caisse : refusée si elle est vide, message visible.
        $payment = SupplierPayment::withoutGlobalScopes()->sole();
        $url = route('paiements-fournisseur.show', $payment);
        $this->actAs($this->patron);
        $this->get($url)->assertSee('Avoir remboursé')->assertSee('Annuler ce remboursement');
        $this->from($url)->followingRedirects()->patch(route('paiements-fournisseur.cancel', $payment), ['reason' => 'Erreur', 'place' => 'coffre'])
            ->assertSee('role="alert"', false)->assertSee('Annuler ce remboursement');
        $this->assertSame(1, SupplierPayment::withoutGlobalScopes()->count());
        $this->from($refund)->post($store, $this->form(1000))->assertSessionHasErrors('shop_id');
        $this->assertAccountsHold();
    }

    public function test_correction_depuis_l_arrivage(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $url = route('arrivages.show', $purchase);
        $send = fn (array $correction) => $this->from($url)->post(route('arrivages.correction', $purchase), ['correction' => $correction + ['idempotency_key' => (string) Str::uuid()]]);

        $this->actAs($this->gerantA);
        $this->get($url)->assertOk()->assertDontSee('Corriger le compte');
        $send(['amount' => '-5000', 'reason' => 'Erreur'])->assertForbidden();

        $this->actAs($this->patron);
        $this->get($url)->assertOk()->assertSee('Corriger le compte');
        $key = (string) Str::uuid();
        // La saisie revient dans la correction, pas dans le paiement affiché à côté.
        $this->followingRedirects();
        $send(['amount' => '-100001', 'reason' => 'Prix mal saisi', 'idempotency_key' => $key])->assertOk()->assertSee('La correction dépasse le montant de la facture.')->assertSee('Prix mal saisi')->assertSee($key)
            ->assertSee('"amount":"-100001"', false)->assertDontSee('value="-100001"', false);
        $this->followRedirects = false;
        // Une correction n'efface pas la nouvelle facture en cours de saisie dans ce navigateur.
        $this->get($url)->assertDontSee('localStorage.removeItem', false);
        $send(['amount' => '-5000', 'reason' => ' '])->assertSessionHasErrors('correction.reason');
        $send(['amount' => '0', 'reason' => 'Erreur'])->assertSessionHasErrors('correction.amount');

        $send(['amount' => '-5000', 'reason' => 'Prix mal saisi', 'idempotency_key' => $key])->assertRedirect($url)->assertSessionHasNoErrors();
        $send(['amount' => '-5000', 'reason' => 'Prix mal saisi', 'idempotency_key' => $key])->assertSessionHasNoErrors();
        $this->assertSame([95000, 1], [$purchase->remaining(), SupplierLedgerEntry::withoutGlobalScopes()->where('type', 'correction')->count()]);
        $this->get($url)->assertSee('Total facturé')->assertSee('Corrections')->assertSee('Prix mal saisi')->assertSee(fcfa(95000));
        $this->assertAccountsHold();
    }

    public function test_lien_depuis_la_caisse(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 60000);
        $this->actAs($this->gerantA);
        $this->postPayment($this->form(60000))->assertSessionHasNoErrors();
        $payment = SupplierPayment::withoutGlobalScopes()->sole();
        $link = route('paiements-fournisseur.show', $payment);

        $this->get(route('caisse.index'))->assertOk()->assertSee($link);

        $this->gerantA->revokePermissionTo('fournisseurs.payer');
        $this->actAs($this->gerantA->fresh());
        $this->get(route('caisse.index'))->assertOk()->assertDontSee($link)->assertSee(route('fournisseurs.show', $this->grossiste));
        $this->assertSame(1, CashMovement::withoutGlobalScopes()->where('source_type', 'supplier_payment')->count());
        $this->assertSame(40000, $purchase->remaining());
    }

    public function test_champs_masques_du_reglement_desactives(): void
    {
        $this->actAs($this->patron);

        $html = $this->get('/arrivages/nouveau')->assertOk()->assertSee('"payFrom":["tiroir","coffre","banque","hors_caisse"]', false)->getContent();

        $this->assertMatchesRegularExpression('/<input id="f-paid"[^>]*:disabled=/', $html);
        $this->assertMatchesRegularExpression('/<input id="f-paid-on"[^>]*:disabled=/', $html);
    }

    public function test_le_mot_arrivage_a_disparu(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $device = Device::withoutGlobalScopes()->where('purchase_id', $purchase->id)->sole();
        $this->payOutside($purchase, 1000);
        $this->actAs($this->patron);

        $pages = [
            '/', '/menu', '/stock', '/stock?imei=999', '/stock/accessoires', '/arrivages', '/arrivages/nouveau', route('arrivages.show', $purchase),
            route('appareils.show', $device), '/fournisseurs', route('fournisseurs.show', $this->grossiste), $this->payUrl(), '/inventaires',
            '/catalogue', '/journal', route('utilisateurs.droits.edit', $this->gerantA),
        ];
        foreach ($pages as $page) {
            $this->assertStringNotContainsStringIgnoringCase('arrivage', $this->text($page), $page);
        }
        session([ShopContext::SESSION_KEY => $this->a->id]);
        $this->assertStringNotContainsStringIgnoringCase('arrivage', $this->text('/caisse'));
        $this->assertStringNotContainsStringIgnoringCase('arrivage', $this->text('/inventaires'));
        session()->forget(ShopContext::SESSION_KEY);
        $this->post('/arrivages', [])->assertSessionHasErrors(['shop_id' => 'Choisissez la boutique qui reçoit cette facture.']);
    }
}
