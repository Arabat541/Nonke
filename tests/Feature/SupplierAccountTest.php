<?php

namespace Tests\Feature;

use App\Enums\PurchaseState;
use App\Enums\SupplierEntryType;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Support\SupplierAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

class SupplierAccountTest extends TestCase
{
    use BuildsSuppliers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
    }

    private function charge(Purchase $purchase, SupplierEntryType $type, int $amount): SupplierLedgerEntry
    {
        return $this->underLock($purchase->shop_id, fn () => SupplierAccount::charge($purchase, $type, $amount, $purchase, $this->patron, 'Motif'));
    }

    private function credit(Supplier $supplier, int $amount, ?Shop $shop = null): SupplierLedgerEntry
    {
        $shop ??= $this->a;

        return $this->underLock($shop->id, fn () => SupplierAccount::creditEntry($shop->id, $supplier->id, SupplierEntryType::Avoir, -$amount, $supplier, $this->patron));
    }

    private function underLock(int $shopId, callable $write): SupplierLedgerEntry
    {
        $this->actAs($this->patron);

        return DB::transaction(function () use ($shopId, $write) {
            Shop::whereKey($shopId)->lockForUpdate()->firstOrFail();

            return $write();
        });
    }

    private function assertRefused(string $field, callable $call): void
    {
        try {
            $call();
            $this->fail('Une StockRuleViolation était attendue.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors);
        }
    }

    public function test_arrivage_a_credit_cree_la_dette(): void
    {
        $supplier = $this->supplier(['name' => 'Grossiste Adjamé', 'payment_terms_days' => 30, 'warranty_days' => 90]);
        $model = PhoneModel::factory()->create();

        $purchase = $this->purchaseOf($supplier, 0, [
            'purchased_on' => '2026-12-20',
            'devices' => [
                ['phone_model_id' => $model->id, 'imei' => '490154203237518', 'condition' => 'occasion', 'acquisition_cost' => 200000],
                ['phone_model_id' => $model->id, 'imei' => '356938035643809', 'condition' => 'neuf', 'acquisition_cost' => 200000],
            ],
            'accessories' => [['accessory_id' => Accessory::factory()->create()->id, 'quantity' => 10, 'unit_cost' => 1500]],
        ])->fresh();

        $this->assertSame(415000, $purchase->total);
        $this->assertSame(415000, $purchase->remaining());
        $this->assertSame(0, $purchase->paid());
        $this->assertSame('Grossiste Adjamé', $purchase->supplier);
        $this->assertTrue($purchase->supplierRecord->is($supplier));
        $this->assertSame('2027-01-19', $purchase->due_on->toDateString());
        $this->assertSame('2027-03-20', $purchase->warrantyEndsOn()->toDateString());
        $this->assertSame([$purchase->id, $purchase->id], Device::withoutGlobalScopes()->pluck('purchase_id')->all());
        $entry = SupplierLedgerEntry::withoutGlobalScopes()->sole();
        $this->assertSame([SupplierEntryType::Achat, 415000, $this->a->id], [$entry->type, $entry->amount, $entry->shop_id]);
        $this->assertTrue($entry->document->is($purchase));
        $this->assertSame(415000, SupplierAccount::balance($supplier->id));
        $this->assertSame(415000, SupplierAccount::balance($supplier->id, $this->a->id));
        $this->assertSame(0, SupplierAccount::balance($supplier->id, $this->b->id));
        $this->assertAccountsHold();
    }

    public function test_date_limite_et_garantie_saisies_l_emportent(): void
    {
        $supplier = $this->supplier(['payment_terms_days' => 30, 'warranty_days' => 90]);

        $purchase = $this->purchaseOf($supplier, 50000, ['due_on' => '2026-12-23', 'warranty_days' => 0])->fresh();

        $this->assertSame('2026-12-23', $purchase->due_on->toDateString());
        $this->assertNull($purchase->warrantyEndsOn());
        $this->assertAccountsHold();
    }

    public function test_arrivage_gratuit_sans_ligne_de_dette(): void
    {
        $purchase = $this->purchaseOf($this->supplier(), 0);

        $this->assertSame(0, SupplierLedgerEntry::withoutGlobalScopes()->count());
        $this->assertSame(PurchaseState::Paye, $purchase->state());
        $this->assertAccountsHold();
    }

    public function test_arrivage_fournisseur_archive_ou_absent_refuse(): void
    {
        $archived = Supplier::factory()->archived()->create();

        $this->assertRefused('supplier_id', fn () => $this->purchaseOf($archived, 50000));
        $this->assertRefused('supplier_id', fn () => $this->purchaseOf($archived, 50000, ['supplier_id' => 999999]));

        $this->assertSame(0, Purchase::withoutGlobalScopes()->count());
        $this->assertSame(0, Device::withoutGlobalScopes()->count());
        $this->assertAccountsHold();
    }

    public function test_date_limite_avant_l_achat_refusee(): void
    {
        $this->assertRefused('due_on', fn () => $this->purchaseOf($this->supplier(), 50000, ['purchased_on' => '2026-12-20', 'due_on' => '2026-12-19']));

        $this->assertSame(0, Purchase::withoutGlobalScopes()->count());
        $this->assertAccountsHold();
    }

    public function test_double_envoi_une_seule_dette(): void
    {
        $supplier = $this->supplier();
        $key = (string) Str::uuid();

        $one = $this->purchaseOf($supplier, 100000, ['idempotency_key' => $key]);
        $two = $this->purchaseOf($supplier, 100000, ['idempotency_key' => $key]);

        $this->assertSame($one->id, $two->id);
        $this->assertSame(100000, SupplierAccount::balance($supplier->id));
        $this->assertSame(1, SupplierLedgerEntry::withoutGlobalScopes()->count());
        $this->assertAccountsHold();
    }

    public function test_etat_de_l_arrivage(): void
    {
        $supplier = $this->supplier();
        $today = $this->purchaseOf($supplier, 100000, ['due_on' => '2026-12-23']);
        $later = $this->purchaseOf($supplier, 100000, ['due_on' => '2027-01-20']);

        $this->assertSame(PurchaseState::APayer, $today->fresh()->state());
        $this->travel(1)->days();
        $this->assertSame(PurchaseState::EnRetard, $today->fresh()->state());

        $this->assertSame(PurchaseState::APayer, $later->fresh()->state());
        $this->payOutside($later, 40000);
        $this->assertSame(PurchaseState::Partiel, $later->fresh()->state());
        $this->payOutside($later, 60000);
        $this->assertSame(PurchaseState::Paye, $later->fresh()->state());
        $this->assertAccountsHold();
    }

    public function test_avoir_regle_la_limite_la_plus_ancienne(): void
    {
        $supplier = $this->supplier();
        $second = $this->purchaseOf($supplier, 50000, ['due_on' => '2027-01-10']);
        $first = $this->purchaseOf($supplier, 80000, ['due_on' => '2027-01-05']);
        $this->assertSame([$first->id, $second->id], SupplierAccount::openPurchases($this->a->id, $supplier->id)->modelKeys());

        $this->credit($supplier, 100000);

        $this->assertSame(0, $first->remaining());
        $this->assertSame(30000, $second->remaining());
        $this->assertSame(0, SupplierAccount::credit($this->a->id, $supplier->id));
        $this->assertSame([30000], SupplierAccount::openPurchases($this->a->id, $supplier->id)->pluck('due')->all());
        $this->assertSame(PurchaseState::Partiel, $second->fresh()->state());
        $this->assertSame(0, $second->paid());
        $this->assertAccountsHold();
    }

    public function test_avoir_sans_dette_reste_disponible_puis_sert_au_prochain_arrivage(): void
    {
        $supplier = $this->supplier();
        $this->credit($supplier, 100000);
        $this->assertSame(100000, SupplierAccount::credit($this->a->id, $supplier->id));
        $this->assertSame(-100000, SupplierAccount::balance($supplier->id));

        // Une autre boutique a son propre compte : l'avoir de A ne règle pas sa dette.
        $other = $this->purchaseOf($supplier, 70000, ['shop_id' => $this->b->id]);
        $this->assertSame(70000, $other->remaining());

        $purchase = $this->purchaseOf($supplier, 150000);

        $this->assertSame(50000, $purchase->remaining());
        $this->assertSame(150000, $purchase->fresh()->total);
        $this->assertSame(0, SupplierAccount::credit($this->a->id, $supplier->id));
        $this->assertAccountsHold();
    }

    public function test_correction_sous_zero_devient_un_avoir(): void
    {
        $supplier = $this->supplier();
        $purchase = $this->purchaseOf($supplier, 100000);
        $this->payOutside($purchase, 100000);

        $this->charge($purchase, SupplierEntryType::Correction, -20000);

        $this->assertSame(0, $purchase->remaining());
        $this->assertSame(-20000, $purchase->corrections());
        $this->assertSame(100000, $purchase->paid());
        $this->assertSame(100000, $purchase->fresh()->total);
        $this->assertSame(20000, SupplierAccount::credit($this->a->id, $supplier->id));
        $this->assertAccountsHold();
    }

    public function test_excedent_d_une_correction_regle_une_autre_facture(): void
    {
        $supplier = $this->supplier();
        $paid = $this->purchaseOf($supplier, 100000);
        $this->payOutside($paid, 100000);
        $open = $this->purchaseOf($supplier, 50000);

        $this->charge($paid, SupplierEntryType::Correction, -20000);

        $this->assertSame(0, $paid->remaining());
        $this->assertSame(30000, $open->remaining());
        $this->assertSame(0, SupplierAccount::credit($this->a->id, $supplier->id));
        $this->assertAccountsHold();
    }

    public function test_correction_rouvre_avec_une_nouvelle_limite(): void
    {
        $supplier = $this->supplier(['payment_terms_days' => 15]);
        $purchase = $this->purchaseOf($supplier, 100000, ['purchased_on' => '2026-11-01']);
        $this->assertSame('2026-11-16', $purchase->fresh()->due_on->toDateString());

        // Encore due : la date limite ne bouge pas.
        $this->charge($purchase, SupplierEntryType::Correction, 5000);
        $this->assertSame('2026-11-16', $purchase->fresh()->due_on->toDateString());

        $this->payOutside($purchase, 105000);
        $this->charge($purchase, SupplierEntryType::Correction, 10000);

        $this->assertSame('2027-01-07', $purchase->fresh()->due_on->toDateString());
        $this->assertSame(10000, $purchase->remaining());
        $this->assertAccountsHold();
    }

    public function test_montant_nul_refuse(): void
    {
        $purchase = $this->purchaseOf($this->supplier(), 100000);

        $this->assertRefused('amount', fn () => $this->charge($purchase, SupplierEntryType::Correction, 0));
        $this->assertAccountsHold();
    }

    public function test_un_non_patron_n_ecrit_pas_dans_le_compte_d_une_autre_boutique(): void
    {
        $purchase = $this->purchaseOf($this->supplier(), 100000);
        $this->actAs($this->gerantB);

        try {
            DB::transaction(fn () => SupplierAccount::charge($purchase, SupplierEntryType::Correction, 5000, $purchase, $this->gerantB));
            $this->fail('Écriture acceptée dans le compte d\'une autre boutique.');
        } catch (LogicException) {
            $this->assertSame(1, SupplierLedgerEntry::withoutGlobalScopes()->count());
        }
        $this->assertAccountsHold();
    }

    public function test_lignes_non_modifiables(): void
    {
        $purchase = $this->purchaseOf($this->supplier(), 100000);
        $payment = $this->payOutside($purchase, 40000);
        $entry = SupplierLedgerEntry::withoutGlobalScopes()->firstOrFail();

        foreach ([$entry, $payment] as $row) {
            foreach ([fn () => $row->update(['amount' => 1]), fn () => $row->delete()] as $write) {
                try {
                    $write();
                    $this->fail('Écriture acceptée sur une ligne en ajout seul.');
                } catch (LogicException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        $this->assertSame(60000, $purchase->remaining());
        $this->assertAccountsHold();
    }

    public function test_formulaire_et_enregistrement_a_l_ecran(): void
    {
        $this->gerantA->givePermissionTo('stock.acheter');
        $supplier = $this->supplier(['name' => 'Grossiste Adjamé', 'payment_terms_days' => 30, 'warranty_days' => 90]);
        $archived = Supplier::factory()->archived()->create(['name' => 'Maison fermée']);
        $data = fn (array $overrides = []) => $overrides + [
            'supplier_id' => $supplier->id, 'purchased_on' => '2026-12-23', 'due_on' => '', 'warranty_days' => '',
            'idempotency_key' => (string) Str::uuid(),
            'devices' => [['phone_model_id' => PhoneModel::factory()->create()->id, 'imei' => '490154203237518', 'condition' => 'occasion', 'acquisition_cost' => '95000']],
        ];

        $this->actAs($this->gerantA);
        $this->get(route('arrivages.create'))->assertOk()->assertSee('Grossiste Adjamé')->assertDontSee('Maison fermée');
        $this->post(route('arrivages.store'), $data(['supplier_id' => $archived->id]))->assertSessionHasErrors('supplier_id');
        $this->post(route('arrivages.store'), $data(['supplier_id' => '']))->assertSessionHasErrors('supplier_id');
        $this->post(route('arrivages.store'), $data(['due_on' => '2026-12-22']))->assertSessionHasErrors('due_on');
        $this->post(route('arrivages.store'), $data(['warranty_days' => '731']))->assertSessionHasErrors('warranty_days');
        $this->assertSame(0, Purchase::withoutGlobalScopes()->count());

        // Champs laissés vides : les délais du fournisseur.
        $this->post(route('arrivages.store'), $data())->assertSessionHasNoErrors();
        $purchase = Purchase::withoutGlobalScopes()->sole();
        $this->assertSame(['2027-01-22', 90], [$purchase->due_on->toDateString(), $purchase->warranty_days]);
        $this->assertAccountsHold();
    }
}
