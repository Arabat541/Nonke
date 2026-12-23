<?php

namespace Tests\Feature;

use App\Actions\Suppliers\SendSupplierReturn;
use App\Enums\DeviceCondition;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierReturnOutcome;
use App\Enums\SupplierReturnStatus;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Support\Settings;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsSupplierReturns;
use Tests\TestCase;

/** Écrans des retours fournisseur : liste, envoi, réponses, fiche appareil, historique et réglage du délai. */
class SupplierReturnScreenTest extends TestCase
{
    use BuildsSupplierReturns, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSupplierReturns();
    }

    /** @return array<string, mixed> */
    private function sendForm(array $overrides = []): array
    {
        return $overrides + ['supplier_id' => $this->grossiste->id, 'reason' => 'Écran défectueux', 'idempotency_key' => (string) Str::uuid()];
    }

    /** Envoie la réponse d'une ligne depuis la fiche du retour. */
    private function answer(SupplierReturnLine $line, array $fields): TestResponse
    {
        return $this->from(route('retours-fournisseur.show', $line->supplier_return_id))
            ->post(route('retours-fournisseur.answer', [$line->supplier_return_id, $line]), [
                'answers' => [$line->id => $fields + ['idempotency_key' => (string) Str::uuid()]],
            ]);
    }

    private function page(SupplierReturn $return): TestResponse
    {
        return $this->get(route('retours-fournisseur.show', $return))->assertOk();
    }

    /** Ce que le formulaire de cette ligne propose. */
    private function form(TestResponse $page, SupplierReturnLine $line): ?array
    {
        return $page->viewData('lines')->firstWhere('id', $line->id)['form'];
    }

    private function lookup(string $imei, array $query = []): TestResponse
    {
        return $this->getJson(route('retours-fournisseur.lookup', ['imei' => $imei] + $query));
    }

    /** Aucun de ces montants dans la source, avec ou sans séparateur de milliers. */
    private function assertNoAmount(TestResponse $response, int ...$amounts): void
    {
        $source = html_entity_decode($response->getContent());
        foreach ($amounts as $amount) {
            $this->assertStringNotContainsString(fcfa($amount), $source);
            $this->assertDoesNotMatchRegularExpression('/(?<!\d)'.$amount.'(?!\d)/', $source);
        }
    }

    private function credits(int $shopId): int
    {
        return -(int) SupplierLedgerEntry::withoutGlobalScopes()->where('shop_id', $shopId)->where('type', SupplierEntryType::Avoir)->sum('amount');
    }

    public function test_parcours_complet_par_l_ecran(): void
    {
        $device = $this->boughtDevice();
        $this->actAs($this->gerantA);

        $this->get(route('retours-fournisseur.create'))->assertOk()->assertSee('Nouveau retour');
        $this->post(route('retours-fournisseur.store'), $this->sendForm(['imeis' => [$device->imei]]))
            ->assertRedirect(route('retours-fournisseur.show', $return = SupplierReturn::sole()))->assertSessionHas('return_sent');
        $this->assertSame(DeviceStatus::RetourFournisseur, $device->fresh()->status);
        $this->page($return)->assertSee('ABG-R0001')->assertSee('Grossiste Adjamé')->assertSee($device->imei)->assertSee('Écran défectueux');
        $this->get(route('retours-fournisseur.index'))->assertOk()->assertSee('ABG-R0001')->assertSee('Envoyé');

        $line = $return->lines()->sole();
        $this->answer($line, ['outcome' => 'avoir', 'credit_mode' => 'montant', 'credit_amount' => '80000'])
            ->assertSessionHasNoErrors()->assertRedirect(route('retours-fournisseur.show', $return));

        $this->assertSame(SupplierReturnStatus::Clos, $return->fresh()->status);
        $this->assertSame(80000, $this->credits($this->a->id));
        $this->assertNull($this->form($this->page($return)->assertSee('Clos'), $line));
        $this->get(route('retours-fournisseur.index'))->assertDontSee('ABG-R0001');
        $this->get(route('retours-fournisseur.index', ['onglet' => 'historique']))->assertSee('ABG-R0001');
        $this->get(route('fournisseurs.show', $this->grossiste))->assertSee('ABG-R0001');
        $this->assertAccountsHold();
    }

    public function test_lookup(): void
    {
        $other = $this->supplier(['name' => 'Bingerville']);
        $mine = $this->boughtDevice(purchase: ['purchased_on' => '2026-11-22', 'warranty_days' => 30]);
        $second = Device::withoutGlobalScopes()->where('purchase_id', $this->purchaseOf($other, 50000)->id)->sole();
        $elsewhere = $this->boughtDevice(purchase: ['shop_id' => $this->b->id]);
        $this->actAs($this->gerantA);

        $this->lookup($mine->imei)->assertOk()->assertExactJson([
            'imei' => $mine->imei, 'model' => $mine->phoneModel->label(),
            'supplier_id' => $this->grossiste->id, 'supplier' => 'Grossiste Adjamé',
            'warranty' => 'garantie terminée le 22/12/2026', 'warranty_warning' => true,
        ]);
        $this->lookup($second->imei, ['supplier_id' => $this->grossiste->id])->assertUnprocessable()
            ->assertJsonPath('message', "Cet appareil n'a pas été acheté chez ce fournisseur.");

        // Une boutique demandée par un gérant est ignorée : la sienne compte.
        $hidden = $this->lookup($elsewhere->imei, ['shop_id' => $this->b->id])->assertUnprocessable()
            ->assertJsonPath('message', 'IMEI introuvable dans le stock de cette boutique.');
        $this->assertStringNotContainsString('Ville Beta', $hidden->getContent());

        $this->lookup('123')->assertUnprocessable()->assertJsonPath('message', "L'IMEI doit compter 15 chiffres.");
        $this->getJson(route('retours-fournisseur.lookup', ['imei' => ['x']]))->assertUnprocessable();
        $other->update(['archived_at' => now()]);
        $this->lookup($second->imei)->assertUnprocessable()->assertJsonPath('message', 'Ce fournisseur est archivé ou introuvable.');

        $this->actAs($this->vendeurA);
        $this->lookup($mine->imei)->assertForbidden();
    }

    /** Mêmes quantités que la règle de l'envoi, pour la boutique et le fournisseur demandés seulement. */
    public function test_accessoires_a_renvoyer(): void
    {
        $coque = Accessory::factory()->create(['name' => 'Coque']);
        [$first, $product] = $this->boughtAccessory($coque, 5, 777);
        [$last] = $this->boughtAccessory($coque, 4, 777);
        $this->boughtAccessory($coque, 9, 777, ['shop_id' => $this->b->id]);
        $this->sendBack(accessories: [['purchase_id' => $first->id, 'product_id' => $product->id, 'quantity' => 2]]);
        $this->cancel($this->sendBack(accessories: [['purchase_id' => $last->id, 'product_id' => $product->id, 'quantity' => 1]]));
        $this->sendBack(accessories: [['purchase_id' => $last->id, 'product_id' => $product->id, 'quantity' => 4]]);

        $url = route('retours-fournisseur.accessories', ['supplier_id' => $this->grossiste->id, 'shop_id' => $this->b->id]);
        $this->actAs($this->gerantA);
        $response = $this->getJson($url)->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.purchase_id', $first->id)->assertJsonPath('0.product_id', $product->id)->assertJsonPath('0.available', 3);
        $this->assertSame(3, SendSupplierReturn::returnable($first, $product->fresh()));
        $this->assertSame(0, SendSupplierReturn::returnable($last, $product->fresh()));
        $this->assertNoAmount($response, 777);

        $this->actAs($this->patron);
        $this->getJson($url)->assertJsonCount(1)->assertJsonPath('0.available', 9);
        $this->actAs($this->vendeurA);
        $this->getJson($url)->assertForbidden();
    }

    public function test_gerant_sans_marges_note_un_avoir_entier(): void
    {
        [$purchase, $product] = $this->boughtAccessory(Accessory::factory()->create(), 5, 4321);
        $device = $this->boughtDevice(cost: 95123);
        $return = $this->sendBack([$device->imei], [['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 5]]);
        [$phone, $cases] = $return->lines()->orderBy('id')->get()->all();
        $amounts = [95123, 4321, 21605, 12963, 108086];
        $this->assertFalse($this->gerantA->can('marges.voir'));

        $page = $this->page($return)->assertSee('Montant entier');
        $this->assertNoAmount($page, ...$amounts);
        $this->assertNull($this->form($page, $phone)['unit_cost']);

        // Trop élevé : refusé sans le chiffre.
        $this->answer($phone, ['outcome' => 'avoir', 'credit_mode' => 'montant', 'credit_amount' => '95124'])
            ->assertSessionHasErrors(["answers.{$phone->id}.credit_amount" => "Montant supérieur au prix d'achat."]);
        $this->assertNoAmount($this->page($return), ...$amounts);

        $this->answer($phone, ['outcome' => 'avoir', 'credit_mode' => 'entier'])->assertSessionHasNoErrors();
        $this->answer($cases, ['outcome' => 'avoir', 'credit_mode' => 'entier', 'quantity' => '3'])->assertSessionHasNoErrors();
        $this->assertSame(95123 + 3 * 4321, $this->credits($this->a->id));
        $this->assertNoAmount($this->page($return), ...$amounts);

        // Avec les marges, les montants sont là.
        $this->gerantA->givePermissionTo('marges.voir');
        $this->actAs($this->gerantA);
        $this->assertSame(4321, $this->form($this->page($return)->assertSee(fcfa(95123))->assertSee(fcfa(108086)), $cases)['unit_cost']);
    }

    /** Un montant oublié n'est jamais compris comme le montant entier. */
    public function test_avoir_sans_montant_refuse(): void
    {
        $line = $this->sendBack([$this->boughtDevice()->imei])->lines()->sole();

        $this->answer($line, ['outcome' => 'avoir', 'credit_mode' => 'montant', 'credit_amount' => ''])
            ->assertSessionHasErrors("answers.{$line->id}.credit_amount");
        $this->answer($line, ['outcome' => 'avoir', 'credit_amount' => '5000'])->assertSessionHasErrors("answers.{$line->id}.credit_mode");
        $this->assertNull($line->fresh()->outcome);
    }

    /** Payer sans voir les marges : le total des avoirs et les frais, jamais le montant d'une ligne d'avoir. */
    public function test_montants_pour_qui_paie_sans_les_marges(): void
    {
        $devices = [$this->boughtDevice(cost: 95123), $this->boughtDevice(cost: 81234), $this->boughtDevice()];
        $return = $this->sendBack(array_map(fn ($d) => $d->imei, $devices));
        [$one, $two, $three] = $return->lines()->orderBy('id')->get()->all();
        $this->answer($one, ['outcome' => 'avoir', 'credit_mode' => 'entier']);
        $this->answer($two, ['outcome' => 'avoir', 'credit_mode' => 'entier']);
        $this->answer($three, ['outcome' => 'repare', 'repair_fee' => '7531'])->assertSessionHasNoErrors();

        $this->assertNoAmount($this->page($return), 95123, 81234, 176357, 7531);
        $this->gerantA->givePermissionTo('fournisseurs.payer');
        $this->actAs($this->gerantA);
        $page = $this->page($return)->assertSee(fcfa(176357))->assertSee(fcfa(7531));
        $this->assertNoAmount($page, 95123, 81234);
    }

    public function test_ecran_sans_nom_de_la_boutique_d_achat(): void
    {
        $device = $this->boughtDevice(['sale_price' => 150000], ['invoice_number' => 'FACT-A-77'], 95123);
        $this->transferToB($device->imei);
        $hidden = ['Ville Alpha', $this->a->displayName(), 'FACT-A-77', 'arrivages/'.$device->purchase_id];
        $this->gerantB->givePermissionTo('fournisseurs.payer');
        // Le transfert reçu nomme la boutique d'envoi depuis l'étape 3 : seul l'achat est caché ici.
        DB::table('stock_movements')->where('type', MovementType::TransfertEntree)->delete();

        $this->actAs($this->gerantB);
        $refusal = 'Cet appareil doit être renvoyé par le patron.';
        $lookup = $this->lookup($device->imei)->assertUnprocessable()->assertJsonPath('message', $refusal);
        $this->from(route('retours-fournisseur.create'))->post(route('retours-fournisseur.store'), $this->sendForm(['imeis' => [$device->imei]]))
            ->assertSessionHasErrors(['imeis.0' => $refusal]);
        $create = $this->get(route('retours-fournisseur.create'))->assertOk();
        $sheet = $this->get(route('appareils.show', $device))->assertOk()->assertSee('Fin de garantie fournisseur')->assertDontSee('Grossiste Adjamé')->assertDontSee('Renvoyer au fournisseur');

        // Le patron renvoie depuis B ; le gérant suit le retour sans apprendre qui a acheté.
        $return = $this->sendBack([$device->imei], actor: $this->patron, overrides: ['shop_id' => $this->b->id]);
        $line = $return->lines()->sole();
        $this->actAs($this->gerantB);
        $pending = $this->page($return)->assertSee('Le patron notera la réponse');
        $this->assertNull($this->form($pending, $line));
        $this->answer($line, ['outcome' => 'avoir', 'credit_mode' => 'entier'])->assertForbidden();

        // Patron qui consulte B : il voit la facture et la boutique qui a acheté.
        $this->actingAs($this->patron)->withSession([ShopContext::SESSION_KEY => $this->b->id]);
        app()->forgetScopedInstances();
        $this->page($return)->assertSee('FACT-A-77')->assertSee('achetée par '.$this->a->displayName());
        $this->answer($line, ['outcome' => 'avoir', 'credit_mode' => 'entier'])->assertSessionHasNoErrors();
        $this->assertSame(95123, $this->credits($this->a->id));

        $this->actAs($this->gerantB);
        $answered = $this->page($return)->assertSee('Avoir');
        $this->assertNoAmount($answered, 95123);
        $history = $this->get(route('appareils.show', $device))->assertSee($return->number);
        foreach ([$lookup, $create, $sheet, $pending, $answered, $history, $this->get(route('retours-fournisseur.index', ['onglet' => 'historique']))] as $response) {
            foreach ($hidden as $text) {
                $this->assertStringNotContainsString($text, html_entity_decode($response->getContent()));
            }
        }
    }

    public function test_cloisonnement(): void
    {
        $return = $this->sendBack([$this->boughtDevice(purchase: ['shop_id' => $this->b->id])->imei], actor: $this->gerantB);
        $line = $return->lines()->sole();
        $mine = $this->sendBack([$this->boughtDevice()->imei]);

        $this->get(route('retours-fournisseur.show', $return))->assertNotFound();
        $this->answer($line, ['outcome' => 'avoir', 'credit_mode' => 'entier'])->assertNotFound();
        $this->patch(route('retours-fournisseur.cancel', $return))->assertNotFound();
        // La ligne d'un autre retour, sous l'adresse du sien.
        $this->post(route('retours-fournisseur.answer', [$mine, $line]), ['answers' => []])->assertNotFound();
        $this->get(route('retours-fournisseur.index'))->assertSee($mine->number)->assertDontSee($return->number);
        $this->get(route('fournisseurs.show', $this->grossiste))->assertSee($mine->number)->assertDontSee($return->number);
        $this->assertNull($line->fresh()->outcome);

        $this->actAs($this->vendeurA);
        $this->get(route('retours-fournisseur.index'))->assertForbidden();
        $this->get(route('retours-fournisseur.create'))->assertForbidden();
        $this->get(route('retours-fournisseur.show', $mine))->assertForbidden();
        $this->post(route('retours-fournisseur.store'), [])->assertForbidden();
        $this->answer($mine->lines()->sole(), ['outcome' => 'avoir'])->assertForbidden();
        $this->patch(route('retours-fournisseur.cancel', $mine))->assertForbidden();
        $this->get(route('stock.devices'))->assertDontSee(route('retours-fournisseur.index'));
    }

    public function test_fiche_appareil(): void
    {
        $device = $this->boughtDevice(purchase: ['purchased_on' => '2026-12-01', 'warranty_days' => 30]);
        $sheet = fn () => $this->get(route('appareils.show', $device))->assertOk();
        $button = 'Renvoyer au fournisseur';
        $this->actAs($this->gerantA);

        // Occasion « à réparer » : l'état d'un appareil revenu d'un SAV.
        foreach ([DeviceStatus::EnStock, DeviceStatus::PretAVendre, DeviceStatus::AReparer] as $status) {
            $device->update(['status' => $status]);
            $sheet()->assertSee('Grossiste Adjamé')->assertSee('31/12/2026')->assertSee($button);
        }
        foreach ([DeviceStatus::Vendu, DeviceStatus::EnTransit, DeviceStatus::Reserve, DeviceStatus::RetourFournisseur] as $status) {
            $device->update(['status' => $status]);
            $sheet()->assertSee('31/12/2026')->assertDontSee($button);
        }

        $device->update(['status' => DeviceStatus::EnStock]);
        $this->actAs($this->vendeurA);
        $sheet()->assertDontSee('Fin de garantie')->assertDontSee('31/12/2026')->assertDontSee($button);

        $device->update(['origin' => DeviceOrigin::Troc, 'purchase_id' => null]);
        $this->actAs($this->gerantA);
        $sheet()->assertDontSee('Fin de garantie')->assertDontSee($button);
    }

    public function test_historique(): void
    {
        $device = $this->boughtDevice();
        $return = $this->sendBack([$device->imei]);
        $this->answer($return->lines()->sole(), ['outcome' => 'remplacement', 'imei' => '490154203237518', 'condition' => 'neuf'])
            ->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $new = Device::where('imei', '490154203237518')->sole();
        $this->assertSame(DeviceCondition::Neuf, $new->condition);
        $url = route('retours-fournisseur.show', $return);

        foreach ([$device, $new] as $item) {
            $this->actAs($this->gerantA);
            $this->get(route('appareils.show', $item))->assertSee($return->number)->assertSee($url);
            $this->actAs($this->vendeurA);
            $this->get(route('appareils.show', $item))->assertOk()->assertSee('fournisseur')->assertDontSee($return->number)->assertDontSee($url);
        }
    }

    public function test_reglage_du_delai(): void
    {
        $form = Settings::DEFAULTS;
        $save = fn (mixed $days) => $this->from('/reglages')->put('/reglages', ['retour_fournisseur_alerte_jours' => $days] + $form);
        $this->actAs($this->patron);

        $this->get('/reglages')->assertOk()->assertSee('retour_fournisseur_alerte_jours')->assertSee('value="14"', false);
        foreach ([0, 366, '', 'x', ['3']] as $refused) {
            $save($refused)->assertSessionHasErrors('retour_fournisseur_alerte_jours');
            $this->get('/reglages')->assertOk();
        }
        foreach ([1, 365] as $days) {
            $save((string) $days)->assertSessionHasNoErrors();
            $this->assertSame($days, app(Settings::class)->get('retour_fournisseur_alerte_jours'));
        }
        $this->get('/journal')->assertSee('Alerte des retours fournisseur (jours)');

        // Le délai réglé décide de l'alerte affichée.
        $save(3);
        $return = $this->sendBack([$this->boughtDevice()->imei]);
        $this->page($return)->assertDontSee('toujours sans réponse complète');
        $this->travel(3)->days();
        $this->page($return)->assertSee('toujours sans réponse complète');
        $this->get(route('retours-fournisseur.index'))->assertSee('En alerte');
    }

    public function test_reponse_rejouee_renvoie_la_premiere(): void
    {
        $return = $this->sendBack([$this->boughtDevice()->imei]);
        $line = $return->lines()->sole();
        $form = ['outcome' => 'avoir', 'credit_mode' => 'entier', 'idempotency_key' => (string) Str::uuid()];

        foreach (range(1, 2) as $i) {
            $this->answer($line, $form)->assertSessionHasNoErrors()->assertRedirect(route('retours-fournisseur.show', $return));
        }
        $this->assertSame(95000, $this->credits($this->a->id));
    }

    public function test_reponse_refusee_reste_sur_sa_ligne(): void
    {
        $coque = Accessory::factory()->create();
        [$p1, $product] = $this->boughtAccessory($coque, 5, 500);
        [$p2] = $this->boughtAccessory($coque, 5, 500);
        $return = $this->sendBack(accessories: [
            ['purchase_id' => $p1->id, 'product_id' => $product->id, 'quantity' => 5],
            ['purchase_id' => $p2->id, 'product_id' => $product->id, 'quantity' => 4],
        ]);
        [$first, $second] = $return->lines()->orderBy('id')->get()->all();
        $key = (string) Str::uuid();

        // Un collègue a noté 2 pièces entre-temps : les 5 affichées ne deviennent pas 3.
        $this->answer($first, ['outcome' => 'remplacement', 'quantity' => '2'])->assertSessionHasNoErrors();
        $this->answer($first, ['outcome' => 'refuse', 'scrapped' => '1', 'quantity' => '5', 'note' => 'Cassées', 'idempotency_key' => $key]);
        $page = $this->page($return)->assertSee("Il n'en reste que 3 en attente de réponse.");
        $kept = $this->form($page, $first);
        $this->assertSame(['refuse', '1', '5', 'Cassées', $key], [$kept['outcome'], $kept['scrapped'], $kept['quantity'], $kept['note'], $kept['key']]);
        $other = $this->form($page, $second);
        $this->assertSame(['', '4', ''], [$other['outcome'], $other['quantity'], $other['note']]);
        $this->assertNotSame($key, $other['key']);
        $this->assertSame(['quantity' => "Il n'en reste que 3 en attente de réponse."], $kept['errors']);
        $this->assertSame([], $other['errors']);

        // Quantité effacée ou absente : refusée, jamais remplacée par toute la ligne.
        $this->answer($first, ['outcome' => 'refuse', 'scrapped' => '0', 'quantity' => ''])->assertSessionHasErrors("answers.{$first->id}.quantity");
        $this->assertSame('', $this->form($this->page($return), $first)['quantity']);
        $this->answer($first, ['outcome' => 'refuse', 'scrapped' => '0'])->assertSessionHasErrors("answers.{$first->id}.quantity");

        // Ligne finie par un collègue : l'erreur s'affiche sur elle, sans formulaire, et la seconde n'est pas touchée.
        $this->answer($first, ['outcome' => 'refuse', 'scrapped' => '0', 'quantity' => '3'])->assertSessionHasNoErrors();
        $this->answer($first, ['outcome' => 'avoir', 'credit_mode' => 'entier', 'quantity' => '3']);
        $row = $this->page($return)->viewData('lines')->firstWhere('id', $first->id);
        $this->assertNull($row['form']);
        $this->assertStringContainsString("n'attend plus de réponse", $row['error']);
        $this->assertNull($second->fresh()->outcome);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_frais_plafonnes_et_saisies_tordues(): void
    {
        $return = $this->sendBack([$this->boughtDevice()->imei]);
        $line = $return->lines()->sole();

        $this->answer($line, ['outcome' => 'repare', 'repair_fee' => '5000000000'])
            ->assertSessionHasErrors(["answers.{$line->id}.repair_fee" => 'Les frais ne doivent pas dépasser 100 000 000 FCFA.']);
        $this->page($return);
        $this->answer($line, ['outcome' => 'repare', 'repair_fee' => ''])->assertSessionHasErrors("answers.{$line->id}.repair_fee");

        foreach (['avoir', 'remplacement', 'repare', 'refuse', ['avoir']] as $outcome) {
            $bad = array_fill_keys(['quantity', 'credit_mode', 'credit_amount', 'imei', 'condition', 'repair_fee', 'scrapped', 'note', 'idempotency_key'], ['x']);
            $this->answer($line, ['outcome' => $outcome] + $bad)->assertRedirect()->assertSessionHasErrors("answers.{$line->id}.note");
            $this->page($return);
        }
        $this->post(route('retours-fournisseur.answer', [$return, $line]), ['answers' => 'x'])->assertSessionHasErrors();
        $this->page($return);
        $this->assertNull($line->fresh()->outcome);

        $bad = array_fill_keys(['shop_id', 'supplier_id', 'reason', 'idempotency_key'], ['x']);
        foreach ([$bad + ['imeis' => [['x']], 'accessories' => ['x']], $bad + ['imeis' => 'x', 'accessories' => 'x'], $bad + ['imeis' => ['a' => 'x']]] as $form) {
            foreach ([$this->gerantA, $this->patron] as $user) {
                $this->actAs($user);
                $this->from(route('retours-fournisseur.create'))->post(route('retours-fournisseur.store'), $form)->assertRedirect()->assertSessionHasErrors('reason');
                $this->get(route('retours-fournisseur.create'))->assertOk();
            }
        }
        $this->get(route('retours-fournisseur.create', ['imei' => ['x'], 'fournisseur' => ['x'], 'boutique' => ['x']]))->assertOk();
        $this->get(route('retours-fournisseur.index', ['onglet' => ['x']]))->assertOk();
        $this->assertSame(1, SupplierReturn::withoutGlobalScopes()->count());
    }

    public function test_avertissements_sans_blocage(): void
    {
        $late = $this->boughtDevice(purchase: ['purchased_on' => '2026-11-22', 'warranty_days' => 30]);
        $this->actAs($this->gerantA);
        $this->post(route('retours-fournisseur.store'), $this->sendForm(['imeis' => [$late->imei]]))
            ->assertSessionHas('warning', fn (string $text) => str_contains($text, "{$late->imei} : garantie terminée le 22/12/2026"));

        $line = SupplierReturn::sole()->lines()->sole();
        $this->answer($line, ['outcome' => 'remplacement', 'imei' => '490154203237519', 'condition' => 'occasion'])
            ->assertSessionHasNoErrors()->assertSessionHas('warning', fn (string $text) => str_contains($text, '490154203237519'));
        $this->assertSame(SupplierReturnOutcome::Remplacement, $line->fresh()->outcome);
    }

    public function test_brouillon_vide_seulement_apres_l_envoi(): void
    {
        $device = $this->boughtDevice();
        $clears = "localStorage.removeItem('nonke.retour.{$this->gerantA->id}')";
        $this->actAs($this->gerantA);
        $form = $this->sendForm(['imeis' => [$device->imei], 'reason' => '']);

        $this->from(route('retours-fournisseur.create'))->post(route('retours-fournisseur.store'), $form)->assertSessionHasErrors('reason');
        $refused = $this->get(route('retours-fournisseur.create'))->assertDontSee($clears, false);
        $this->assertSame([$device->imei], $refused->viewData('config')['old']['imeis']);
        $this->assertSame($form['idempotency_key'], $refused->viewData('config')['idempotencyKey']);

        // Double envoi du même formulaire : un seul retour.
        $form['reason'] = 'Panne';
        foreach (range(1, 2) as $i) {
            $sent = $this->followingRedirects()->post(route('retours-fournisseur.store'), $form)->assertOk()->assertSee($clears, false);
        }
        $this->assertSame(1, SupplierReturn::count());

        $this->answer(SupplierReturn::sole()->lines()->sole(), ['outcome' => 'refuse']);
        $this->page(SupplierReturn::sole())->assertDontSee($clears, false);
    }

    public function test_patron_choisit_la_boutique(): void
    {
        $inA = $this->boughtDevice();
        $inB = $this->boughtDevice(purchase: ['shop_id' => $this->b->id]);
        $this->actAs($this->patron);
        $url = route('retours-fournisseur.create');

        $this->assertSame('', $this->get($url)->assertSee('Ville Alpha')->viewData('config')['defaults']['shop_id']);
        $this->lookup($inA->imei)->assertUnprocessable()->assertJsonPath('message', "Choisissez d'abord la boutique.");
        $this->from($url)->post(route('retours-fournisseur.store'), $this->sendForm(['imeis' => [$inA->imei]]))
            ->assertSessionHasErrors(['shop_id' => 'Choisissez la boutique.']);

        // Il consulte B dans un autre onglet : la boutique du formulaire reste celle de l'envoi.
        $this->withSession([ShopContext::SESSION_KEY => $this->b->id]);
        app()->forgetScopedInstances();
        $this->from($url)->post(route('retours-fournisseur.store'), $this->sendForm(['shop_id' => $this->a->id, 'imeis' => [$inB->imei]]))
            ->assertSessionHasErrors('imeis.0');
        $this->assertEquals($this->a->id, $this->get($url)->viewData('config')['old']['shop_id']);
        $this->followingRedirects()->post(route('retours-fournisseur.store'), $this->sendForm(['shop_id' => $this->a->id, 'imeis' => [$inA->imei]]))
            ->assertOk()->assertSee('ABG-R0001');
        $this->assertSame($this->a->id, SupplierReturn::withoutGlobalScopes()->sole()->shop_id);
        $this->assertSame(DeviceStatus::EnStock, $inB->fresh()->status);
    }

    public function test_annulation_par_l_ecran(): void
    {
        $device = $this->boughtDevice();
        $return = $this->sendBack([$device->imei]);
        $this->page($return)->assertSee('Annuler le retour');
        $cancel = fn () => $this->from(route('retours-fournisseur.show', $return))->patch(route('retours-fournisseur.cancel', $return));

        $cancel()->assertSessionHasNoErrors()->assertRedirect(route('retours-fournisseur.show', $return));
        $this->assertSame(DeviceStatus::EnStock, $device->fresh()->status);
        $this->page($return)->assertSee('Annulé')->assertDontSee('Annuler le retour');
        $cancel()->assertSessionHasErrors('general');

        // Inventaire ouvert : le refus se lit sur la page.
        $return = $this->sendBack([$device->imei]);
        $this->openInventory($this->a);
        $this->actAs($this->gerantA);
        $this->from(route('retours-fournisseur.show', $return))->followingRedirects()->patch(route('retours-fournisseur.cancel', $return))
            ->assertOk()->assertSee('Un inventaire est en cours');
    }

    public function test_liste_paginee_nombre_de_requetes_constant(): void
    {
        $send = fn (int $times) => array_map(fn () => $this->sendBack([$this->boughtDevice()->imei]), range(1, $times));
        $count = function (string $url): int {
            $this->actAs($this->patron);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $urls = [route('retours-fournisseur.index'), route('fournisseurs.show', $this->grossiste)];
        $send(2);
        $count($urls[0]); // remplit le cache des droits et des réglages
        $few = array_map($count, $urls);
        $send(24);
        $this->assertSame($few[0], $count($urls[0]));
        $this->assertSame($few[1], $count($urls[1]));

        $page = $this->get($urls[0])->viewData('returns');
        $this->assertSame([25, 26], [$page->count(), $page->total()]);
    }

    public function test_fiche_nombre_de_requetes_constant_pour_un_gerant(): void
    {
        $count = function (int $devices): int {
            $return = $this->sendBack(array_map(fn () => $this->boughtDevice()->imei, range(1, $devices)));
            $this->actAs($this->gerantA);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page($return)->assertSee('En attente');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count(1); // remplit le cache des droits et des réglages

        $this->assertSame($count(2), $count(8));
    }
}
