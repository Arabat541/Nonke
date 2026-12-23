<?php

namespace Tests\Feature;

use App\Enums\PurchaseState;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

/** Onglet « Factures fournisseurs » du stock. */
class PurchaseIndexTest extends TestCase
{
    use BuildsSuppliers, RefreshDatabase;

    private Supplier $grossiste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
        $this->gerantA->givePermissionTo('fournisseurs.payer');
        $this->grossiste = $this->supplier(['name' => 'Grossiste Adjamé']);
    }

    /** @return list<int> factures de la page, dans l'ordre affiché */
    private function listed(string $query = ''): array
    {
        return $this->get('/arrivages'.$query)->assertOk()->viewData('purchases')->modelKeys();
    }

    /** Une facture par état ; celle dont la date limite est aujourd'hui est « à payer ». @return array<string, Purchase> */
    private function onePerState(): array
    {
        $paid = $this->purchaseOf($this->grossiste, 100000, ['purchased_on' => '2026-12-01', 'due_on' => '2026-12-10']);
        $this->payOutside($paid, 100000);
        // En retard même si une partie est payée.
        $late = $this->purchaseOf($this->grossiste, 100000, ['purchased_on' => '2026-12-01', 'due_on' => '2026-12-22']);
        $this->payOutside($late, 10000);
        $partial = $this->purchaseOf($this->grossiste, 100000, ['due_on' => '2026-12-23']);
        $this->payOutside($partial, 40000);
        $due = $this->purchaseOf($this->grossiste, 100000, ['due_on' => '2026-12-23']);

        return ['paye' => $paid, 'en_retard' => $late, 'partiel' => $partial, 'a_payer' => $due];
    }

    public function test_liste_de_la_boutique(): void
    {
        $old = $this->purchaseOf($this->grossiste, 100000, ['purchased_on' => '2026-12-01', 'invoice_number' => 'F-001']);
        $new = $this->purchaseOf($this->grossiste, 110000);
        $middle = $this->purchaseOf($this->grossiste, 120000, ['purchased_on' => '2026-12-10']);
        $other = $this->purchaseOf($this->grossiste, 130000, ['shop_id' => $this->b->id, 'invoice_number' => 'F-B']);

        $this->actAs($this->gerantA);
        $this->assertSame([$new->id, $middle->id, $old->id], $this->listed());
        $this->get('/arrivages')->assertSee('Factures fournisseurs')->assertSee('F-001')->assertSee("Sans numéro (n° {$new->id})")
            ->assertSee(fcfa(120000))->assertDontSee('F-B')->assertDontSee(fcfa(130000))
            ->assertDontSee('Nouvelle facture');

        // Patron en vue « toutes » : celles de chaque boutique, avec son nom.
        $this->actAs($this->patron);
        $this->assertContains($other->id, $this->listed());
        $this->get('/arrivages')->assertSee($this->b->displayName())->assertSee('Nouvelle facture');

        Purchase::factory()->count(23)->create(['shop_id' => $this->a->id, 'supplier_id' => $this->grossiste->id]);
        $this->actAs($this->gerantA);
        $this->assertCount(25, $this->listed());
        $this->assertCount(1, $this->listed('?page=2'));
    }

    public function test_recherche_par_numero_et_fournisseur(): void
    {
        $first = $this->purchaseOf($this->grossiste, 100000, ['invoice_number' => 'F-001']);
        $second = $this->purchaseOf($this->supplier(['name' => 'Maison Treich']), 100000, ['invoice_number' => 'F%002']);

        $this->actAs($this->gerantA);
        $this->assertSame([$first->id], $this->listed('?q=f-00'));
        $this->assertSame([$first->id], $this->listed('?q=adjame'));
        $this->assertSame([$second->id], $this->listed('?q='.urlencode('F%0')));
        $this->assertSame([], $this->listed('?q=inconnu'));

        // Fiche renommée depuis : l'ancien nom (celui de la facture) et le nouveau la retrouvent.
        $this->grossiste->update(['name' => 'Koumassi Mobile']);
        $this->assertSame([$first->id], $this->listed('?q=koumassi'));
        $this->assertSame([$first->id], $this->listed('?q=adjame'));
    }

    public function test_filtre_par_etat(): void
    {
        $byState = $this->onePerState();
        // Facture gratuite : aucune ligne de compte, donc payée. Avoir utilisé : payée en partie.
        $free = $this->purchaseOf($this->grossiste, 0);

        $this->actAs($this->gerantA);
        $this->assertSame([$free->id, $byState['paye']->id], $this->listed('?etat=paye'));
        foreach (['en_retard', 'partiel', 'a_payer'] as $state) {
            $this->assertSame([$byState[$state]->id], $this->listed("?etat={$state}"), $state);
        }
        $this->assertCount(5, $this->listed('?etat=inconnu'));
        $this->assertCount(5, $this->listed('?etat[]=paye'));

        // Le filtre SQL et Purchase::state() disent la même chose, aujourd'hui, demain et sans date limite.
        $agree = function (): void {
            foreach (PurchaseState::cases() as $state) {
                $expected = Purchase::all()->filter(fn (Purchase $p) => $p->state() === $state)->pluck('id')->values()->all();
                $this->assertEqualsCanonicalizing($expected, Purchase::inState($state)->get()->modelKeys(), $state->value);
                $loaded = Purchase::withAccount()->get()->filter(fn (Purchase $p) => $p->state() === $state)->pluck('id')->values()->all();
                $this->assertEqualsCanonicalizing($expected, $loaded, $state->value);
            }
        };
        $agree();
        $this->travel(1)->days();
        $this->assertCount(3, $this->listed('?etat=en_retard'));
        $agree();
        DB::table('purchases')->update(['due_on' => null]);
        $this->assertSame([], $this->listed('?etat=en_retard'));
        $agree();
    }

    public function test_montants_et_etat_caches(): void
    {
        $this->onePerState();
        $buyer = User::factory()->vendeur($this->a)->create();
        $buyer->givePermissionTo('stock.acheter');

        $this->actAs($buyer);
        $this->assertCount(4, $this->listed('?etat=paye'));
        $html = $this->get('/arrivages?etat=paye')->assertOk()->assertSee('Nouvelle facture')->assertSee('Grossiste Adjamé')->getContent();
        foreach (['FCFA', 'En retard', 'Payée', 'À payer', 'Reste', 'name="etat"', '100000', "100\u{00A0}000", '2026-12-22', '22/12/2026'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
    }

    public function test_acces(): void
    {
        $this->actAs($this->vendeurA);
        $this->get('/arrivages')->assertForbidden();
        $this->get('/stock')->assertOk()->assertDontSee(route('arrivages.index').'"', false);

        $this->actAs($this->gerantA);
        foreach (['/stock', '/stock/accessoires', '/arrivages'] as $page) {
            $this->get($page)->assertOk()->assertSee('href="'.route('arrivages.index').'"', false);
        }
    }

    public function test_nombre_de_requetes_constant(): void
    {
        $count = function (): int {
            $this->actAs($this->patron);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/arrivages')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 3) as $i) {
            $this->purchaseOf($this->grossiste, 100000);
        }
        $few = $count();
        foreach (range(1, 20) as $i) {
            $this->purchaseOf($this->grossiste, 100000, ['shop_id' => ($i % 2 ? $this->a : $this->b)->id]);
        }
        $this->assertSame($few, $count());
    }
}
