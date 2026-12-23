<?php

namespace Tests\Feature;

use App\Actions\Stock\SetDevicePrice;
use App\Actions\Suppliers\AnswerSupplierReturnLine;
use App\Actions\Suppliers\CancelSupplierReturn;
use App\Actions\Suppliers\SendSupplierReturn;
use App\Enums\DeviceCondition;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\InventoryStatus;
use App\Enums\MovementType;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierReturnOutcome as Outcome;
use App\Enums\SupplierReturnStatus;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Support\ActivityPresenter;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSupplierReturns;
use Tests\TestCase;

class SupplierAnswerTest extends TestCase
{
    use BuildsSupplierReturns, RefreshDatabase;

    private const NEW_IMEI = '359999999999999';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSupplierReturns();
    }

    private function answer(SupplierReturnLine $line, Outcome $outcome, array $data = [], ?User $actor = null): SupplierReturnLine
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(AnswerSupplierReturnLine::class)->handle($actor, $line, $outcome, $data + ['idempotency_key' => (string) Str::uuid()]);
    }

    /** Ligne d'un appareil renvoyé par le gérant de A. */
    private function sentDevice(array $attributes = [], int $cost = 100000, array $purchase = []): SupplierReturnLine
    {
        return $this->sendBack([$this->boughtDevice($attributes, $purchase, $cost)->imei])->lines()->sole();
    }

    /** Ligne de $sent chargeurs à 1 500 F, renvoyés sur 10 achetés. */
    private function sentAccessory(int $sent = 5): SupplierReturnLine
    {
        [$purchase, $product] = $this->boughtAccessory(Accessory::factory()->create(), 10, 1500);

        return $this->sendBack(accessories: [['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => $sent]])->lines()->sole();
    }

    private function device(int $id): Device
    {
        return Device::withoutGlobalScopes()->findOrFail($id);
    }

    private function product(SupplierReturnLine $line): Product
    {
        return Product::withoutGlobalScopes()->findOrFail($line->item_id);
    }

    private function debt(): int
    {
        return SupplierAccount::balance($this->grossiste->id, $this->a->id);
    }

    private function movements(): int
    {
        return StockMovement::withoutGlobalScopes()->count();
    }

    private function entries(): int
    {
        return SupplierLedgerEntry::withoutGlobalScopes()->count();
    }

    private function lastMovement(): StockMovement
    {
        return StockMovement::withoutGlobalScopes()->latest('id')->first();
    }

    private function lastLog(Outcome $outcome): array
    {
        return Activity::withoutGlobalScopes()->where('description', 'Réponse du fournisseur : '.$outcome->label())->latest('id')->firstOrFail()->properties->toArray();
    }

    private function assertAllHolds(): void
    {
        $this->assertAccountsHold();
        $this->assertQuantitiesMatchMovements();
    }

    public function test_avoir_entier(): void
    {
        $line = $this->sentDevice();
        $this->assertSame(100000, $this->debt());
        $movements = $this->movements();

        $answer = $this->answer($line, Outcome::Avoir, ['credit_amount' => null, 'note' => '  Accordé au téléphone ']);

        $this->assertTrue($answer->is($line));
        $this->assertSame([Outcome::Avoir, 100000, $this->gerantA->id, 'Accordé au téléphone'],
            [$answer->outcome, $answer->credit_amount, $answer->resolved_by, $answer->note]);
        $this->assertNotNull($answer->resolved_at);
        $this->assertSame(0, $this->debt());
        $this->assertSame(DeviceStatus::Rendu, $this->device($line->item_id)->status);
        $this->assertSame($movements, $this->movements());

        $return = $line->supplierReturn()->sole();
        $this->assertSame([SupplierReturnStatus::Clos, $this->gerantA->id], [$return->status, $return->closed_by]);
        $this->assertNotNull($return->closed_at);

        $entry = SupplierLedgerEntry::withoutGlobalScopes()->where('type', SupplierEntryType::Avoir)->sole();
        $this->assertSame([-100000, null, $this->a->id], [$entry->amount, $entry->purchase_id, $entry->shop_id]);
        $this->assertTrue($entry->document->is($return));

        $log = Activity::withoutGlobalScopes()->where('log_name', 'fournisseur')->where('description', 'Réponse du fournisseur : Avoir')->sole();
        $this->assertSame([$this->a->id, $return->number, 100000, 100000, 0],
            [$log->shop_id, $log->properties['number'], $log->properties['amount'], $log->properties['balance_before'], $log->properties['balance_after']]);
        $this->assertEquals([['imei' => $line->item->imei, 'status_before' => 'retour_fournisseur', 'status_after' => 'rendu']], $log->properties['devices']);
        $this->assertAllHolds();
    }

    /** Facture déjà payée : l'avoir reste disponible. */
    public function test_avoir_sur_une_facture_payee(): void
    {
        $line = $this->sentDevice();
        $this->payOutside(Purchase::withoutGlobalScopes()->findOrFail($line->purchase_id), 100000);

        $this->answer($line, Outcome::Avoir);

        $this->assertSame(100000, SupplierAccount::credit($this->a->id, $this->grossiste->id));
        $this->assertAllHolds();
    }

    public function test_avoir_partiel_et_limites(): void
    {
        $line = $this->sentDevice();
        $this->assertFalse($this->gerantA->can('marges.voir'));

        $message = $this->assertRefused('credit_amount', fn () => $this->answer($line, Outcome::Avoir, ['credit_amount' => 100001]));
        $this->assertSame("Montant supérieur au prix d'achat.", $message);
        foreach ([0, -1, 'abc', 1000.5] as $amount) {
            $this->assertRefused('credit_amount', fn () => $this->answer($line, Outcome::Avoir, ['credit_amount' => $amount]));
        }

        $this->assertSame(80000, $this->answer($line, Outcome::Avoir, ['credit_amount' => 80000])->credit_amount);
        $this->assertSame(20000, $this->debt());

        // Accessoire : le plafond suit la quantité répondue, pas celle de la ligne.
        $chargers = $this->sentAccessory();
        $this->assertRefused('credit_amount', fn () => $this->answer($chargers, Outcome::Avoir, ['quantity' => 2, 'credit_amount' => 3001]));
        $this->answer($chargers, Outcome::Avoir, ['quantity' => 2, 'credit_amount' => 3000]);

        // Article offert : aucun avoir, même « du montant entier ».
        $free = $this->sentDevice(cost: 0);
        $this->assertRefused('credit_amount', fn () => $this->answer($free, Outcome::Avoir));
        $this->assertAllHolds();
    }

    public function test_avoir_d_un_appareil_transfere_credite_la_boutique_d_achat(): void
    {
        $device = $this->boughtDevice(cost: 100000);
        $this->transferToB($device->imei);
        $line = $this->sendBack([$device->imei], actor: $this->patron, overrides: ['shop_id' => $this->b->id])->lines()->sole();

        $this->actAs($this->gerantB);
        $this->assertFalse(AnswerSupplierReturnLine::allowed($this->gerantB, $line->fresh()));
        $this->assertTrue(AnswerSupplierReturnLine::allowed($this->patron, $line->fresh()));
        try {
            $this->answer($line, Outcome::Avoir, actor: $this->gerantB);
            $this->fail('Le gérant de B ne peut pas répondre.');
        } catch (AuthorizationException) {
            $this->assertSame(100000, $this->debt());
        }

        $this->answer($line, Outcome::Avoir, actor: $this->patron);

        $this->assertSame(0, $this->debt());
        $this->assertSame(0, SupplierLedgerEntry::withoutGlobalScopes()->where('shop_id', $this->b->id)->count());
        $this->assertSame($this->b->id, Activity::withoutGlobalScopes()->where('description', 'Réponse du fournisseur : Avoir')->sole()->shop_id);
        $this->assertAllHolds();
    }

    /** Le stock bouge dans la boutique qui renvoie, les frais vont au compte de celle qui a acheté. */
    public function test_repare_et_remplace_pour_un_appareil_transfere(): void
    {
        $one = $this->boughtDevice(cost: 100000);
        $two = $this->boughtDevice(cost: 100000);
        $this->transferToB($one->imei);
        $this->transferToB($two->imei);
        [$repaired, $replaced] = $this->sendBack([$one->imei, $two->imei], actor: $this->patron, overrides: ['shop_id' => $this->b->id])
            ->lines()->orderBy('id')->get()->all();

        $this->answer($repaired, Outcome::Repare, ['repair_fee' => 15000], $this->patron);
        $this->assertSame($this->b->id, $this->lastMovement()->shop_id);
        $new = $this->answer($replaced, Outcome::Remplacement, ['imei' => self::NEW_IMEI, 'condition' => 'occasion'], $this->patron)->replacementDevice;

        $this->assertSame([$this->b->id, $two->purchase_id], [$new->shop_id, $new->purchase_id]);
        $this->assertSame($this->b->id, $this->lastMovement()->shop_id);
        $this->assertSame(215000, $this->debt());
        $this->assertSame(0, SupplierLedgerEntry::withoutGlobalScopes()->where('shop_id', $this->b->id)->count());
        $this->assertAllHolds();
    }

    public function test_remplacement_meme_etat(): void
    {
        $line = $this->sentDevice(['sale_price' => 250000, 'repair_cost' => 7000, 'storage' => '128 Go'], 200000, ['purchased_on' => '2026-12-01', 'warranty_days' => 90]);
        $old = $this->device($line->item_id);
        $entries = $this->entries();

        $answer = $this->answer($line, Outcome::Remplacement, ['imei' => '35 999999 999999 9', 'condition' => 'occasion']);

        $new = $answer->replacementDevice;
        $this->assertSame(
            [self::NEW_IMEI, $this->a->id, DeviceStatus::EnStock, DeviceCondition::Occasion, DeviceOrigin::Achat, $old->phone_model_id, 200000, 0, 250000, '128 Go', $old->purchase_id],
            [$new->imei, $new->shop_id, $new->status, $new->condition, $new->origin, $new->phone_model_id, $new->acquisition_cost, $new->repair_cost, $new->sale_price, $new->storage, $new->purchase_id],
        );
        $this->assertSame('2027-03-01', $new->purchase->warrantyEndsOn()->toDateString());
        $movement = $this->lastMovement();
        $this->assertSame([MovementType::RemplacementFournisseur, 1, 'device', $new->id, 200000, $this->a->id],
            [$movement->type, $movement->quantity, $movement->item_type, $movement->item_id, $movement->unit_cost, $movement->shop_id]);
        $this->assertTrue($movement->document->is($line->supplierReturn));
        $this->assertSame(DeviceStatus::Rendu, $old->fresh()->status);
        $this->assertSame($entries, $this->entries());
        $this->assertSame(SupplierReturnStatus::Clos, $line->supplierReturn()->sole()->status);
        $log = $this->lastLog(Outcome::Remplacement);
        $this->assertEquals(['imei' => self::NEW_IMEI, 'condition' => 'occasion'], $log['replacement']);
        $this->assertEquals([['imei' => $old->imei, 'status_before' => 'retour_fournisseur', 'status_after' => 'rendu']], $log['devices']);
        $this->assertArrayNotHasKey('amount', $log);
        $this->assertAllHolds();
    }

    public function test_remplacement_neuf_apres_sav(): void
    {
        $line = $this->sentDevice(['status' => DeviceStatus::AReparer, 'sale_price' => null]);

        $new = $this->answer($line, Outcome::Remplacement, ['imei' => self::NEW_IMEI, 'condition' => 'neuf'])->replacementDevice;

        $this->assertSame([DeviceCondition::Neuf, DeviceStatus::EnStock, null], [$new->condition, $new->status, $new->sale_price]);
        $this->assertFalse($new->isSellable());
        $this->actAs($this->patron);
        app(SetDevicePrice::class)->handle($this->patron, $new, 300000, false);
        $this->assertTrue($new->fresh()->isSellable());

        // Prix d'un autre état : jamais repris.
        $priced = $this->answer($this->sentDevice(['sale_price' => 150000]), Outcome::Remplacement, ['imei' => '359999999999998', 'condition' => 'neuf']);
        $this->assertNull($priced->replacementDevice->sale_price);
        $this->assertAllHolds();
    }

    public function test_remplacement_imei_deja_en_stock(): void
    {
        $line = $this->sentDevice();
        $this->actAs($this->patron); // un gérant connecté écrirait dans sa boutique
        $inB = $this->deviceIn($this->b, ['imei' => self::NEW_IMEI]);
        $replace = fn (string $imei, ?User $actor = null) => $this->answer($line, Outcome::Remplacement, ['imei' => $imei, 'condition' => 'occasion'], $actor);

        $this->assertSame('Cet IMEI est déjà en stock.', $this->assertRefused('imei', fn () => $replace(self::NEW_IMEI)));
        $this->assertStringContainsString('Ville Beta', $this->assertRefused('imei', fn () => $replace(self::NEW_IMEI, $this->patron)));
        $this->assertSame("C'est le même appareil : choisissez Réparé.", $this->assertRefused('imei', fn () => $replace($line->item->imei)));
        $this->assertSame("L'IMEI doit compter 15 chiffres.", $this->assertRefused('imei', fn () => $replace('12345')));
        $this->assertRefused('condition', fn () => $this->answer($line, Outcome::Remplacement, ['imei' => '359999999999998']));

        // Vendu ailleurs : sa fiche est rouverte dans la boutique qui renvoie.
        $inB->update(['status' => DeviceStatus::Vendu]);
        $new = $replace(self::NEW_IMEI)->replacementDevice;
        $this->assertTrue($new->is($inB));
        $this->assertSame([$this->a->id, DeviceStatus::EnStock, 100000, $line->purchase_id], [$new->shop_id, $new->status, $new->acquisition_cost, $new->purchase_id]);
        $this->assertAllHolds();
    }

    public function test_remplacement_d_accessoires(): void
    {
        $line = $this->sentAccessory();
        $entries = $this->entries();

        $this->answer($line, Outcome::Remplacement);

        $this->assertSame([10, 1500], [$this->product($line)->quantity, $this->product($line)->average_cost]);
        $this->assertSame([MovementType::RemplacementFournisseur, 5], [$this->lastMovement()->type, $this->lastMovement()->quantity]);
        $this->assertSame($entries, $this->entries());
        $this->assertAllHolds();
    }

    public function test_repare(): void
    {
        $line = $this->sentDevice(['status' => DeviceStatus::AReparer, 'repair_cost' => 5000, 'sale_price' => 150000]);
        foreach ([-1, 'abc', 10.5] as $fee) {
            $this->assertRefused('repair_fee', fn () => $this->answer($line, Outcome::Repare, ['repair_fee' => $fee]));
        }

        $this->assertSame(15000, $this->answer($line, Outcome::Repare, ['repair_fee' => 15000])->repair_fee);

        $device = $this->device($line->item_id);
        $this->assertSame([DeviceStatus::PretAVendre, 20000, 100000, 150000], [$device->status, $device->repair_cost, $device->acquisition_cost, $device->sale_price]);
        $this->assertSame([MovementType::RetourFournisseur, 1], [$this->lastMovement()->type, $this->lastMovement()->quantity]);
        $this->assertSame(115000, $this->debt());
        $entry = SupplierLedgerEntry::withoutGlobalScopes()->where('type', SupplierEntryType::FraisReparation)->sole();
        $this->assertSame([15000, $line->purchase_id], [$entry->amount, $entry->purchase_id]);
        $this->assertTrue($entry->document->is($line->supplierReturn));
        $log = $this->lastLog(Outcome::Repare);
        $this->assertSame([5000, 20000, 15000, 100000, 115000],
            [$log['repair_cost_before'], $log['repair_cost_after'], $log['amount'], $log['balance_before'], $log['balance_after']]);
        $this->assertEquals([['imei' => $line->item->imei, 'status_before' => 'retour_fournisseur', 'status_after' => 'pret_a_vendre']], $log['devices']);

        $line = $this->sentDevice();
        $entries = $this->entries();
        $this->answer($line, Outcome::Repare, ['repair_fee' => 0]);
        $this->assertSame([DeviceStatus::EnStock, 0], [$this->device($line->item_id)->status, $this->device($line->item_id)->repair_cost]);
        $this->assertArrayNotHasKey('repair_cost_before', $this->lastLog(Outcome::Repare));
        $this->assertSame($entries, $this->entries());
        $this->assertAllHolds();
    }

    public function test_refuse(): void
    {
        $line = $this->sentDevice(['sale_price' => 150000]);
        $entries = $this->entries();
        $this->answer($line, Outcome::Refuse);
        $device = $this->device($line->item_id);
        $this->assertSame(DeviceStatus::AReparer, $device->status);
        $this->assertFalse($device->isSellable());
        $this->assertSame([MovementType::RetourFournisseur, 1], [$this->lastMovement()->type, $this->lastMovement()->quantity]);
        $this->assertSame($entries, $this->entries());

        $kept = $this->sentAccessory();
        $this->answer($kept, Outcome::Refuse);
        $this->assertSame(10, $this->product($kept)->quantity);
        $this->assertSame([MovementType::RetourFournisseur, 5], [$this->lastMovement()->type, $this->lastMovement()->quantity]);
        $log = $this->lastLog(Outcome::Refuse);
        $this->assertEquals([['accessory' => $kept->item->accessory->name, 'quantity' => 5, 'stock_before' => 5, 'stock_after' => 10]], $log['accessories']);
        $this->assertArrayNotHasKey('scrapped', $log);

        $scrapped = $this->sentAccessory();
        $answer = $this->answer($scrapped, Outcome::Refuse, ['scrapped' => true, 'note' => 'Brûlés']);
        $this->assertTrue($answer->scrapped);
        $this->assertSame(5, $this->product($scrapped)->quantity);
        $this->assertSame([MovementType::Perte, 0, '5 pièces jetées : Brûlés'],
            [$this->lastMovement()->type, $this->lastMovement()->quantity, $this->lastMovement()->reason]);
        $log = $this->lastLog(Outcome::Refuse);
        $this->assertSame([true, 'Brûlés'], [$log['scrapped'], $log['note']]);
        $this->assertEquals([['accessory' => $scrapped->item->accessory->name, 'quantity' => 5, 'stock_before' => 5, 'stock_after' => 5]], $log['accessories']);
        $this->assertAllHolds();
    }

    public function test_repare_refuse_pour_un_accessoire(): void
    {
        $line = $this->sentAccessory();

        $this->assertRefused('outcome', fn () => $this->answer($line, Outcome::Repare, ['repair_fee' => 0]));
        $this->assertAllHolds();
    }

    public function test_reponse_partielle(): void
    {
        $line = $this->sentAccessory();
        foreach ([0, -1, 6, 'abc'] as $quantity) {
            $this->assertRefused('quantity', fn () => $this->answer($line, Outcome::Avoir, ['quantity' => $quantity]));
        }

        $credit = $this->answer($line, Outcome::Avoir, ['quantity' => 3]);

        $this->assertFalse($credit->is($line));
        $this->assertSame([3, 4500, 1500, $line->purchase_id, $line->item_id],
            [$credit->quantity, $credit->credit_amount, $credit->unit_cost, $credit->purchase_id, $credit->item_id]);
        $this->assertSame([2, null, null], [$line->fresh()->quantity, $line->fresh()->outcome, $line->fresh()->idempotency_key]);
        $this->assertSame(SupplierReturnStatus::Envoye, $line->supplierReturn()->sole()->status);
        $this->assertSame(10500, $this->debt());

        // Écran resté sur 5 pièces : il n'en reste que 2 sans réponse.
        $this->assertRefused('quantity', fn () => $this->answer($line, Outcome::Refuse, ['quantity' => 5]));
        $this->answer($line, Outcome::Refuse, ['quantity' => 2]);

        $this->assertSame([[Outcome::Refuse, 2], [Outcome::Avoir, 3]],
            SupplierReturnLine::orderBy('id')->get()->map(fn ($l) => [$l->outcome, $l->quantity])->all());
        $this->assertSame(SupplierReturnStatus::Clos, $line->supplierReturn()->sole()->status);
        $this->assertSame(7, $this->product($line)->quantity);
        $this->assertAllHolds();
    }

    public function test_reponse_partielle_double_envoi(): void
    {
        $line = $this->sentAccessory();
        $data = ['quantity' => 1, 'idempotency_key' => (string) Str::uuid()];

        $first = $this->answer($line, Outcome::Avoir, $data);
        $entries = $this->entries();
        // Rejeu, même avec un inventaire ouvert ou des champs devenus faux : la première réponse, rien d'écrit.
        $second = $this->answer($line, Outcome::Avoir, $data);
        $this->openInventory($this->a);
        $third = $this->answer($line, Outcome::Refuse, ['quantity' => 99] + $data);

        $this->assertTrue($first->is($second));
        $this->assertTrue($first->is($third));
        $this->assertSame([4, null], [$line->fresh()->quantity, $line->fresh()->outcome]);
        $this->assertSame(2, SupplierReturnLine::count());
        $this->assertSame($entries, $this->entries());
        $this->assertSame(13500, $this->debt());
        $this->assertSame(1, Activity::withoutGlobalScopes()->where('description', 'Réponse du fournisseur : Avoir')->count());

        // Le jeton d'une autre boutique ne donne jamais sa réponse.
        $this->actAs($this->patron);
        $inB = $this->boughtDevice(purchase: ['shop_id' => $this->b->id]);
        $lineB = $this->sendBack([$inB->imei], actor: $this->gerantB)->lines()->sole();
        try {
            $this->answer($lineB, Outcome::Avoir, $data, $this->gerantB);
            $this->fail("La réponse d'une autre boutique ne se lit pas.");
        } catch (AuthorizationException) {
            $this->assertNull($lineB->fresh()->outcome);
        }
        $this->assertAllHolds();
    }

    /** Double appui simultané : le premier envoi se termine pendant que le second attend le verrou de la boutique. */
    public function test_reponse_partielle_double_envoi_simultane(): void
    {
        $line = $this->sentAccessory();
        $data = ['quantity' => 1, 'idempotency_key' => (string) Str::uuid()];
        $first = null;
        DB::listen(function ($query) use (&$first, $line, $data) {
            if ($first === null && str_contains($query->sql, '`shops`') && str_contains($query->sql, 'for update')) {
                $first = false;
                $first = $this->answer($line, Outcome::Avoir, $data);
            }
        });

        $second = $this->answer($line, Outcome::Avoir, $data);

        $this->assertInstanceOf(SupplierReturnLine::class, $first);
        $this->assertTrue($first->is($second));
        $this->assertSame([4, 2], [$line->fresh()->quantity, SupplierReturnLine::count()]);
        $this->assertSame(13500, $this->debt());
        $this->assertAllHolds();
    }

    public function test_quantite_de_nouveau_renvoyable(): void
    {
        $line = $this->sentAccessory();
        $purchase = Purchase::withoutGlobalScopes()->findOrFail($line->purchase_id);
        // Assez de stock pour que seul le droit de renvoyer sur cette facture compte.
        $this->boughtAccessory($line->item->accessory, 20, 1500);
        $returnable = fn () => SendSupplierReturn::returnable($purchase, $this->product($line));
        $this->assertSame(5, $returnable());

        $this->answer($line, Outcome::Avoir, ['quantity' => 1]);
        $this->assertSame(5, $returnable());
        $this->answer($line, Outcome::Refuse, ['quantity' => 1, 'scrapped' => true]);
        $this->assertSame(5, $returnable());
        $this->answer($line, Outcome::Refuse, ['quantity' => 2]);
        $this->assertSame(7, $returnable());
        $this->answer($line, Outcome::Remplacement);
        $this->assertSame(8, $returnable());
        $this->assertAllHolds();
    }

    public function test_reponse_deja_donnee_refusee(): void
    {
        $line = $this->sentDevice();
        $stale = $line->fresh();
        $this->answer($line, Outcome::Avoir);

        $this->assertFalse(AnswerSupplierReturnLine::allowed($this->patron, $line->fresh()));
        $this->assertRefused('line', fn () => $this->answer($stale, Outcome::Repare));

        $cancelled = $this->sentDevice();
        $this->cancel($cancelled->supplierReturn);
        $this->assertRefused('line', fn () => $this->answer($cancelled, Outcome::Avoir));
        $this->assertAllHolds();
    }

    public function test_annulation_refusee_apres_une_reponse(): void
    {
        $line = $this->sentAccessory();
        $this->answer($line, Outcome::Avoir, ['quantity' => 1]);
        $return = $line->supplierReturn()->sole();

        $this->assertFalse(CancelSupplierReturn::allowed($this->patron, $return));
        $this->assertRefused('return', fn () => $this->cancel($return));
        $this->assertAllHolds();
    }

    public function test_droits(): void
    {
        $line = $this->sentDevice();

        $this->assertTrue(AnswerSupplierReturnLine::allowed($this->gerantA, $line));
        foreach ([$this->vendeurA, $this->gerantB] as $actor) {
            $this->assertFalse(AnswerSupplierReturnLine::allowed($actor, $line));
            try {
                $this->answer($line, Outcome::Avoir, actor: $actor);
                $this->fail('Réponse refusée attendue.');
            } catch (AuthorizationException) {
                $this->assertNull($line->fresh()->outcome);
            }
        }
        $this->assertAllHolds();
    }

    public function test_note_trop_longue_refusee(): void
    {
        $line = $this->sentDevice();

        $this->assertRefused('note', fn () => $this->answer($line, Outcome::Avoir, ['note' => str_repeat('a', 256)]));
        $this->assertAllHolds();
    }

    public function test_inventaire_ouvert(): void
    {
        $line = $this->sentAccessory();
        $device = $this->sentDevice();
        $inventory = $this->openInventory($this->a);

        $this->assertRefused('shop', fn () => $this->answer($line, Outcome::Remplacement));
        $this->assertRefused('shop', fn () => $this->answer($device, Outcome::Remplacement, ['imei' => self::NEW_IMEI, 'condition' => 'occasion']));
        $this->assertRefused('shop', fn () => $this->answer($device, Outcome::Repare));
        $this->assertRefused('shop', fn () => $this->answer($line, Outcome::Refuse));
        $this->assertRefused('shop', fn () => $this->answer($line, Outcome::Refuse, ['scrapped' => true]));
        $this->assertSame(Outcome::Avoir, $this->answer($device, Outcome::Avoir)->outcome);

        // L'inventaire de la boutique qui a acheté ne bloque pas celle qui renvoie.
        $inventory->update(['status' => InventoryStatus::Annule]);
        $moved = $this->boughtDevice();
        $this->transferToB($moved->imei);
        $fromB = $this->sendBack([$moved->imei], actor: $this->patron, overrides: ['shop_id' => $this->b->id])->lines()->sole();
        $this->openInventory($this->a);
        $this->assertSame(Outcome::Repare, $this->answer($fromB, Outcome::Repare, ['repair_fee' => 1000], $this->patron)->outcome);
        $this->assertAllHolds();
    }

    /** Article acheté par A, renvoyé par B : l'entrée est celle de B, le solde celui de A, et le journal le dit. */
    public function test_journal_dit_de_quelle_boutique_est_le_compte(): void
    {
        $rows = function (): Collection {
            $log = Activity::withoutGlobalScopes()->where('description', 'Réponse du fournisseur : Avoir')->latest('id')->first();

            return collect(ActivityPresenter::changes('fournisseur', $log->properties->all(), $log->shop_id))->keyBy('label');
        };
        $moved = $this->boughtDevice();
        $this->transferToB($moved->imei);
        $line = $this->sendBack([$moved->imei], actor: $this->patron, overrides: ['shop_id' => $this->b->id])->lines()->sole();
        $this->answer($line, Outcome::Avoir, actor: $this->patron);

        $label = 'Solde du compte de '.$this->a->displayName();
        $this->assertSame(fcfa(0), $rows()[$label]['new']);
        $this->actAs($this->patron);
        $this->get('/journal')->assertOk()->assertSee($label);

        // Une ancienne entrée, sans la boutique du compte, se lit toujours.
        $log = Activity::withoutGlobalScopes()->where('description', 'Réponse du fournisseur : Avoir')->sole();
        DB::table('activity_log')->where('id', $log->id)->update(['properties' => json_encode($log->properties->except('account_shop_id'))]);
        $this->assertSame(fcfa(0), $rows()['Solde du compte']['new']);
        $this->get('/journal')->assertOk()->assertSee('Solde du compte')->assertDontSee($label);

        // Même boutique : rien à préciser.
        $this->answer($this->sentDevice(), Outcome::Avoir);
        $this->assertTrue($rows()->has('Solde du compte'));
    }
}
