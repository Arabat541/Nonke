<?php

namespace Tests\Feature;

use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierEntryType;
use App\Models\Accessory;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Support\SupplierAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSupplierReturns;
use Tests\TestCase;

/**
 * Formulaire renvoyé avec un jeton déjà utilisé (bouton Retour, réponse perdue, double appui) : rien n'est écrit et l'écran
 * dit ce qui avait été enregistré, jamais « enregistré » comme si l'envoi venait de réussir.
 */
class SupplierReplayTest extends TestCase
{
    use BuildsSupplierReturns, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:02:00');
        $this->setUpSupplierReturns();
        $this->gerantA->givePermissionTo('stock.acheter', 'fournisseurs.payer');
        $this->gerantB->givePermissionTo('stock.acheter', 'fournisseurs.payer');
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);
    }

    /** @return array<string, mixed> */
    private function money(int $amount, array $overrides = []): array
    {
        return $overrides + ['place' => 'tiroir', 'bucket' => 'especes', 'amount' => $amount, 'idempotency_key' => (string) Str::uuid()];
    }

    /** @return array<string, mixed> */
    private function invoice(array $settlement, array $overrides = []): array
    {
        return $overrides + [
            'supplier_id' => $this->grossiste->id,
            'invoice_number' => 'F-001',
            'purchased_on' => '2026-12-23',
            'idempotency_key' => (string) Str::uuid(),
            // Clé de contrôle fausse : l'avertissement cite cet IMEI.
            'devices' => [['phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => '490154203237519', 'condition' => 'occasion', 'acquisition_cost' => '110000']],
            'settlement' => $settlement,
        ];
    }

    private function creditNote(int $amount): void
    {
        $this->actAs($this->patron);
        DB::transaction(function () use ($amount) {
            Shop::whereKey($this->a->id)->lockForUpdate()->firstOrFail();
            SupplierAccount::creditEntry($this->a->id, $this->grossiste->id, SupplierEntryType::Avoir, -$amount, $this->grossiste, $this->patron);
        });
    }

    /** @return array<int, mixed> */
    private function written(): array
    {
        return [
            ...array_map(fn (string $model) => $model::query()->withoutGlobalScopes()->orderBy('id')->get()->toArray(), [
                Purchase::class, SupplierPayment::class, SupplierLedgerEntry::class, CashMovement::class, StockMovement::class,
                Device::class, Product::class, SupplierReturn::class, SupplierReturnLine::class,
            ]),
            $this->drawer($this->a), DB::table('activity_log')->count(),
        ];
    }

    /**
     * Le premier envoi réussit ; $again (même jeton, contenu différent) puis $form à l'identique n'écrivent rien et
     * annoncent $first, à part des messages de réussite.
     */
    private function assertReplayed(User $user, string $url, array $form, array $again, string $success, string $first): void
    {
        $this->actAs($user);
        $response = $this->post($url, $form)->assertSessionHasNoErrors()->assertSessionHas('status', $success)->assertSessionMissing('replayed');
        $target = $response->headers->get('Location');
        $before = $this->written();
        $this->travel(5)->minutes();

        foreach ([$again, $form] as $sent) {
            $this->get($target); // consomme les messages de l'envoi précédent
            $this->post($url, $sent)->assertSessionHasNoErrors()->assertRedirect($target)->assertSessionMissing('status')
                ->assertSessionHas('replayed', "Ce formulaire avait déjà servi : {$first} à 10:02. Rien de nouveau n'a été enregistré.");
            $this->assertSame($before, $this->written());
            $this->get($target)->assertOk()->assertSee('Ce formulaire avait déjà servi')->assertDontSee($success);
        }
        $this->assertAccountsHold();
    }

    public function test_paiement(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $form = $this->money(60000);

        $this->assertReplayed($this->gerantA, route('fournisseurs.paiements.store', $this->grossiste), $form, ['amount' => 25000] + $form,
            'Paiement enregistré.', 'paiement de '.fcfa(60000).' enregistré');
        $this->assertSame(440000, $this->drawer($this->a)['especes']);
    }

    public function test_paiement_depuis_la_facture(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $form = $this->money(60000);

        $this->assertReplayed($this->gerantA, route('arrivages.pay', $purchase), $form, ['amount' => 25000] + $form,
            'Paiement enregistré.', 'paiement de '.fcfa(60000).' enregistré');
        $this->assertSame(40000, $purchase->remaining());
    }

    public function test_un_autre_jour_la_date_est_dite(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $form = $this->money(60000);
        $url = route('fournisseurs.paiements.store', $this->grossiste);
        $this->actAs($this->gerantA);
        $this->post($url, $form)->assertSessionHasNoErrors();

        $this->travel(1)->days();
        $this->post($url, $form)->assertSessionHas('replayed', fn (string $message) => str_contains($message, 'enregistré le 23/12/2026 à 10:02.'));
    }

    public function test_avoir_rembourse(): void
    {
        $this->creditNote(50000);
        $form = $this->money(30000);

        $this->assertReplayed($this->gerantA, route('fournisseurs.avoir.store', $this->grossiste), $form, ['amount' => 10000] + $form,
            'Remboursement enregistré.', 'remboursement de '.fcfa(30000).' enregistré');
        $this->assertSame(530000, $this->drawer($this->a)['especes']);
    }

    public function test_correction(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 100000);
        $form = ['amount' => '5000', 'reason' => 'Prix mal saisi', 'idempotency_key' => (string) Str::uuid()];

        $this->assertReplayed($this->patron, route('arrivages.correction', $purchase), ['correction' => $form], ['correction' => ['amount' => '-9000'] + $form],
            'Correction enregistrée.', 'correction de +'.fcfa(5000).' enregistrée');
        $this->assertSame(105000, $purchase->remaining());
    }

    public function test_facture_jeton_rejoue_avec_un_autre_reglement(): void
    {
        $form = $this->invoice(['mode' => 'credit']);
        $paid = ['mode' => 'partiel', 'source' => 'caisse', 'place' => 'tiroir', 'bucket' => 'especes', 'amount' => '40000'];

        $this->assertReplayed($this->gerantA, route('arrivages.store'), $form, ['settlement' => $paid, 'invoice_number' => 'F-002'] + $form,
            'Facture enregistrée.', 'facture « F-001 » enregistrée');
        $this->assertSame(110000, Purchase::withoutGlobalScopes()->sole()->remaining());
        $this->assertSame(500000, $this->drawer($this->a)['especes']);

        // Le brouillon est vidé aussi au rejeu, et l'avertissement sur l'IMEI n'est pas perdu.
        $this->post(route('arrivages.store'), $form)->assertSessionHas('purchase_saved', true)
            ->assertSessionHas('warning', fn (string $warning) => str_contains($warning, '490154203237519'));
    }

    public function test_retour(): void
    {
        [$one, $two] = [$this->boughtDevice(), $this->boughtDevice()];
        $form = ['supplier_id' => $this->grossiste->id, 'reason' => 'Écran défectueux', 'idempotency_key' => (string) Str::uuid(), 'imeis' => [$one->imei]];

        $this->assertReplayed($this->gerantA, route('retours-fournisseur.store'), $form, ['imeis' => [$two->imei]] + $form,
            'Retour envoyé.', 'retour ABG-R0001 envoyé');
        $this->post(route('retours-fournisseur.store'), $form)->assertSessionHas('return_sent', true);
    }

    /** Réponse complète : la ligne est modifiée. Réponse partielle : une nouvelle ligne la porte. */
    public function test_reponse_complete_ou_partielle(): void
    {
        [$purchase, $product] = $this->boughtAccessory(Accessory::factory()->create(), 10, 1500);
        $send = fn () => $this->sendBack(accessories: [['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 5]])->lines()->sole();
        $url = fn (SupplierReturnLine $line) => route('retours-fournisseur.answer', [$line->supplier_return_id, $line]);
        $form = fn () => ['outcome' => 'avoir', 'credit_mode' => 'montant', 'credit_amount' => '1000', 'quantity' => '2', 'idempotency_key' => (string) Str::uuid()];
        $refused = ['outcome' => 'refuse', 'scrapped' => '1'];

        // Sans marges.voir : le montant de l'avoir n'est pas dit.
        $line = $send();
        $partial = $form();
        $this->assertReplayed($this->gerantA, $url($line), ['answers' => [$line->id => $partial]], ['answers' => [$line->id => $refused + $partial]],
            'Réponse enregistrée.', 'réponse « Avoir » (2 pièces) enregistrée');

        $this->travelTo('2026-12-23 10:02:00');
        $full = ['quantity' => '3'] + $form();
        $this->assertReplayed($this->patron, $url($line), ['answers' => [$line->id => $full]], ['answers' => [$line->id => $refused + $full]],
            'Réponse enregistrée : le retour est clos.', 'réponse « Avoir » (3 pièces, '.fcfa(1000).') enregistrée');
    }

    public function test_frais_dits_a_qui_voit_les_montants(): void
    {
        $line = $this->sendBack([$this->boughtDevice()->imei])->lines()->sole();
        $form = ['outcome' => 'repare', 'repair_fee' => '4000', 'idempotency_key' => (string) Str::uuid()];
        $url = route('retours-fournisseur.answer', [$line->supplier_return_id, $line]);

        $this->assertReplayed($this->gerantA, $url, ['answers' => [$line->id => $form]], ['answers' => [$line->id => ['repair_fee' => '9000'] + $form]],
            'Réponse enregistrée : le retour est clos.', 'réponse « Réparé » ('.fcfa(4000).') enregistrée');

        $this->gerantA->revokePermissionTo('fournisseurs.payer');
        $this->actAs($this->gerantA->fresh());
        $this->post($url, ['answers' => [$line->id => $form]])->assertSessionHas('replayed', fn (string $message) => ! str_contains($message, 'FCFA'));
    }

    /** Un jeton d'une autre boutique est refusé, sans rien montrer d'elle. */
    public function test_jeton_d_une_autre_boutique(): void
    {
        $this->purchaseOf($this->grossiste, 100000);
        $inB = $this->purchaseOf($this->grossiste, 100000, ['shop_id' => $this->b->id]);
        $this->creditNote(150000);
        $payment = $this->money(10000);
        $refund = $this->money(20000);
        $invoice = $this->invoice(['mode' => 'credit']);
        $this->actAs($this->gerantA);
        $this->post(route('fournisseurs.avoir.store', $this->grossiste), $refund)->assertSessionHasNoErrors();
        $this->post(route('arrivages.store'), $invoice)->assertSessionHasNoErrors();
        $this->post(route('fournisseurs.paiements.store', $this->grossiste), $payment)->assertSessionHasNoErrors();
        $before = $this->written();

        $this->actAs($this->gerantB);
        foreach ([
            [route('fournisseurs.paiements.store', $this->grossiste), $payment],
            [route('arrivages.pay', $inB), $payment],
            [route('fournisseurs.avoir.store', $this->grossiste), $refund],
            [route('arrivages.store'), $invoice],
        ] as [$url, $form]) {
            $this->post($url, $form)->assertForbidden();
        }
        $this->assertNull(session('warning'));
        $this->assertSame($before, $this->written());
    }
}
