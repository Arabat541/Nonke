<?php

namespace Tests\Feature;

use App\Actions\Stock\CorrectDevice;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\SendTransfer;
use App\Actions\Stock\SetDevicePrice;
use App\Actions\Suppliers\CancelSupplierReturn;
use App\Actions\Suppliers\SendSupplierReturn;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\InventoryStatus;
use App\Enums\MovementType;
use App\Enums\SupplierReturnOutcome;
use App\Enums\SupplierReturnStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Accessory;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Support\Settings;
use App\Support\ShopContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsSuppliers;
use Tests\TestCase;

class SupplierReturnTest extends TestCase
{
    use BuildsSuppliers, RefreshDatabase;

    private Supplier $grossiste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
        $this->grossiste = $this->supplier(['name' => 'Grossiste Adjamé']);
    }

    /** Retour de la boutique de l'acteur (A pour le patron), par le gérant de A sauf indication contraire. */
    private function sendBack(array $imeis = [], array $accessories = [], ?User $actor = null, array $overrides = []): SupplierReturn
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(SendSupplierReturn::class)->handle($actor, $overrides + [
            'shop_id' => $actor->shop_id ?? $this->a->id,
            'supplier_id' => $this->grossiste->id,
            'reason' => 'Écran défectueux',
            'idempotency_key' => (string) Str::uuid(),
            'imeis' => $imeis,
            'accessories' => $accessories,
        ]);
    }

    private function cancel(SupplierReturn $return, ?User $actor = null): SupplierReturn
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(CancelSupplierReturn::class)->handle($actor, $return);
    }

    /** Appareil acheté 95 000 F chez le grossiste par la boutique A. */
    private function boughtDevice(array $attributes = [], array $purchase = []): Device
    {
        $purchase = $this->purchaseOf($this->grossiste, 95000, $purchase);
        $device = Device::withoutGlobalScopes()->where('purchase_id', $purchase->id)->sole();
        $device->update($attributes);

        return $device;
    }

    /** @return array{0: Purchase, 1: Product} */
    private function boughtAccessory(Accessory $accessory, int $quantity, int $cost, array $overrides = []): array
    {
        $purchase = $this->purchaseOf($this->grossiste, 0, $overrides + [
            'devices' => [], 'accessories' => [['accessory_id' => $accessory->id, 'quantity' => $quantity, 'unit_cost' => $cost, 'sale_price' => 3000]],
        ]);

        return [$purchase, Product::withoutGlobalScopes()->where('shop_id', $purchase->shop_id)->where('accessory_id', $accessory->id)->sole()];
    }

    private function transferToB(string $imei): void
    {
        $this->actAs($this->patron);
        $transfer = app(SendTransfer::class)->handle($this->patron, [
            'from_shop_id' => $this->a->id, 'to_shop_id' => $this->b->id,
            'idempotency_key' => (string) Str::uuid(), 'imeis' => [$imei],
        ]);
        app(ReceiveTransfer::class)->handle($this->patron, $transfer, []);
    }

    private function openInventory(Shop $shop): Inventory
    {
        $this->actAs($this->patron);

        return Inventory::create(['shop_id' => $shop->id, 'status' => InventoryStatus::Ouvert, 'opened_by' => $this->patron->id]);
    }

    /** Le refus porte sur ce champ, et rien n'est écrit. Renvoie le message. */
    private function assertRefused(string $field, callable $fn): string
    {
        $written = fn () => [
            SupplierReturn::withoutGlobalScopes()->count(), SupplierReturnLine::count(), StockMovement::withoutGlobalScopes()->count(),
            Device::withoutGlobalScopes()->orderBy('id')->get(['id', 'shop_id', 'status'])->toArray(),
            Product::withoutGlobalScopes()->orderBy('id')->get(['id', 'quantity'])->toArray(),
        ];
        $before = $written();

        try {
            $fn();
        } catch (StockRuleViolation $e) {
            $this->assertSame([$field], array_keys($e->errors), json_encode($e->errors));
            $this->assertSame($before, $written());

            return $e->errors[$field];
        }

        $this->fail('Une règle aurait dû refuser.');
    }

    public function test_envoi_d_un_appareil(): void
    {
        $device = $this->boughtDevice(['status' => DeviceStatus::PretAVendre, 'repair_cost' => 5000, 'sale_price' => 150000]);
        $other = $this->boughtDevice();
        $ledger = SupplierLedgerEntry::withoutGlobalScopes()->count();

        $return = $this->sendBack([$device->imei]);

        $this->assertSame(['ABG-R0001', SupplierReturnStatus::Envoye, $this->a->id, 'Écran défectueux', $this->gerantA->id],
            [$return->number, $return->status, $return->shop_id, $return->reason, $return->sent_by]);
        $line = $return->lines()->sole();
        $this->assertTrue($line->isDevice());
        $this->assertTrue($line->isPending());
        $this->assertTrue($line->item->is($device));
        $this->assertTrue($line->purchase->is(Purchase::withoutGlobalScopes()->find($device->purchase_id)));
        $this->assertSame([1, 95000, DeviceStatus::PretAVendre], [$line->quantity, $line->unit_cost, $line->previous_status]);

        $device->refresh();
        $this->assertSame([DeviceStatus::RetourFournisseur, $this->a->id, 150000], [$device->status, $device->shop_id, $device->sale_price]);
        $movement = StockMovement::withoutGlobalScopes()->where('type', MovementType::RetourFournisseur)->sole();
        $this->assertSame([-1, $device->id, $this->a->id], [$movement->quantity, $movement->item_id, $movement->shop_id]);
        $this->assertTrue($movement->document->is($return));

        // Rien dans le compte du fournisseur.
        $this->assertSame($ledger, SupplierLedgerEntry::withoutGlobalScopes()->count());
        $log = Activity::withoutGlobalScopes()->where('log_name', 'fournisseur')->where('description', 'Retour envoyé')->sole();
        $this->assertSame([$this->a->id, 'ABG-R0001'], [$log->shop_id, $log->properties['number']]);

        $this->assertSame('ABG-R0002', $this->sendBack([$other->imei])->number);
        $this->assertAccountsHold();
    }

    /** « Chez le fournisseur » et « rendu » : ni listés, ni comptés, ni vendables, ni transférables, ni modifiables. */
    #[DataProvider('outOfStock')]
    public function test_statut_hors_du_stock(DeviceStatus $status): void
    {
        $device = $this->boughtDevice(['status' => $status, 'sale_price' => 150000]);
        $inStock = $this->boughtDevice(['sale_price' => 150000]);

        $this->assertFalse($device->isSellable());
        $this->assertRefusedBy(fn () => $this->sell(['imeis' => [$device->imei], 'payments' => [['method' => 'especes', 'amount' => 150000]]]));
        $this->assertRefusedBy(fn () => $this->transferToB($device->imei));

        $this->actAs($this->patron);
        $this->get(route('stock.devices'))->assertOk()->assertSee($inStock->imei)->assertDontSee($device->imei)
            ->assertViewHas('counts', fn (array $counts) => $counts['devices'] === 1);
        $this->get(route('stock.devices', ['statut' => $status->value]))->assertOk()->assertSee($device->imei)->assertDontSee($inStock->imei);
        $this->get(route('dashboard'))->assertOk()->assertViewHas('stock', fn (array $stock) => $stock['devices'] === 1);

        $this->assertFalse(SetDevicePrice::allowed($this->patron, $device));
        $this->assertFalse(CorrectDevice::allowed($this->patron, $device));

        // Fiche ouverte avant l'envoi : le statut est relu sous le verrou.
        $stale = $device->replicate()->forceFill(['id' => $device->id, 'status' => DeviceStatus::EnStock]);
        $this->assertTrue(CorrectDevice::allowed($this->patron, $stale));
        $this->assertRefused('imei', fn () => app(CorrectDevice::class)->handle($this->patron, $stale, [
            'phone_model_id' => $device->phone_model_id, 'imei' => $device->imei, 'condition' => 'occasion', 'acquisition_cost' => 90000,
        ]));
        $this->assertSame(95000, $device->fresh()->acquisition_cost);
    }

    public static function outOfStock(): array
    {
        return ['chez le fournisseur' => [DeviceStatus::RetourFournisseur], 'rendu' => [DeviceStatus::Rendu]];
    }

    private function assertRefusedBy(callable $fn): void
    {
        try {
            $fn();
        } catch (StockRuleViolation) {
            return;
        }
        $this->fail('Une règle aurait dû refuser.');
    }

    #[DataProvider('refusedDevices')]
    public function test_appareil_refuse(string $message, array $attributes = [], bool $otherSupplier = false, int $times = 1, bool $unknown = false): void
    {
        $device = $this->boughtDevice($attributes);
        $overrides = $otherSupplier ? ['supplier_id' => $this->supplier()->id] : [];
        $imei = $unknown ? '359999999999999' : $device->imei;

        $refusal = $this->assertRefused('imeis.'.($times - 1), fn () => $this->sendBack(array_fill(0, $times, $imei), overrides: $overrides));

        $this->assertStringContainsString($message, $refusal);
    }

    public static function refusedDevices(): array
    {
        return [
            'vendu' => ['« Vendu »', ['status' => DeviceStatus::Vendu]],
            'réservé' => ['« Réservé »', ['status' => DeviceStatus::Reserve]],
            'en transit' => ['« En transit »', ['status' => DeviceStatus::EnTransit]],
            'perdu' => ['« Perdu »', ['status' => DeviceStatus::Perdu]],
            'déjà chez le fournisseur' => ['« Chez le fournisseur »', ['status' => DeviceStatus::RetourFournisseur]],
            'rendu' => ['« Rendu au fournisseur »', ['status' => DeviceStatus::Rendu]],
            'troc' => ['pas été acheté à un fournisseur', ['origin' => DeviceOrigin::Troc]],
            'sans facture' => ['pas été acheté à un fournisseur', ['purchase_id' => null]],
            'autre fournisseur' => ['pas été acheté chez ce fournisseur', [], true],
            'introuvable' => ['IMEI introuvable dans le stock de cette boutique.', [], false, 1, true],
            'saisi deux fois' => ['Cet IMEI est saisi deux fois.', [], false, 2],
        ];
    }

    public function test_imei_mal_forme_refuse(): void
    {
        $this->assertRefused('imeis.0', fn () => $this->sendBack(['12345']));
    }

    /** Un article refusé annule tout le retour. */
    public function test_un_article_refuse_annule_tout(): void
    {
        $device = $this->boughtDevice();

        $this->assertRefused('imeis.1', fn () => $this->sendBack([$device->imei, '359999999999999']));
        $this->assertSame('ABG-R0001', $this->sendBack([$device->imei])->number);
    }

    public function test_appareil_transfere(): void
    {
        $device = $this->boughtDevice(['sale_price' => 150000]);
        $this->transferToB($device->imei);

        $message = $this->assertRefused('imeis.0', fn () => $this->sendBack([$device->imei], actor: $this->gerantB));
        $this->assertSame('Cet appareil doit être renvoyé par le patron.', $message);
        $this->assertStringNotContainsString('Ville Alpha', $message);

        $return = $this->sendBack([$device->imei], actor: $this->patron, overrides: ['shop_id' => $this->b->id]);

        $this->assertSame([$this->b->id, 'BBB-R0001'], [$return->shop_id, $return->number]);
        $this->assertSame($device->purchase_id, $return->lines()->sole()->purchase_id);
        $this->assertSame($this->a->id, Purchase::withoutGlobalScopes()->find($device->purchase_id)->shop_id);
        $this->assertSame($this->b->id, StockMovement::withoutGlobalScopes()->where('type', MovementType::RetourFournisseur)->sole()->shop_id);

        // Annuler touche au compte d'une autre boutique : patron seul, comme l'envoi.
        $this->assertFalse(CancelSupplierReturn::allowed($this->gerantB, $return));
        try {
            $this->cancel($return, $this->gerantB);
            $this->fail('Le gérant ne peut pas annuler ce retour.');
        } catch (AuthorizationException) {
            $this->assertSame(DeviceStatus::RetourFournisseur, $device->fresh()->status);
        }
        $this->cancel($return, $this->patron);
        $this->assertSame([DeviceStatus::EnStock, $this->b->id], [Device::withoutGlobalScopes()->find($device->id)->status, Device::withoutGlobalScopes()->find($device->id)->shop_id]);
    }

    public function test_appareil_d_une_autre_boutique(): void
    {
        $device = $this->boughtDevice(purchase: ['shop_id' => $this->b->id]);

        $message = $this->assertRefused('imeis.0', fn () => $this->sendBack([$device->imei]));

        $this->assertSame('IMEI introuvable dans le stock de cette boutique.', $message);
    }

    public function test_accessoire(): void
    {
        $chargeur = Accessory::factory()->create(['name' => 'Chargeur USB-C']);
        [$purchase, $product] = $this->boughtAccessory($chargeur, 10, 1500);
        $line = fn (int $quantity, ?Purchase $p = null) => [['purchase_id' => ($p ?? $purchase)->id, 'product_id' => $product->id, 'quantity' => $quantity]];
        $this->sell(['accessories' => [['product_id' => $product->id, 'quantity' => 4]], 'payments' => [['method' => 'especes', 'amount' => 12000]]]);
        $this->assertSame(6, SendSupplierReturn::returnable($purchase, $product->fresh()));

        $this->assertStringContainsString('6', $this->assertRefused('accessories.0.quantity', fn () => $this->sendBack(accessories: $line(7))));

        $return = $this->sendBack(accessories: $line(5));
        $this->assertSame(1, $product->fresh()->quantity);
        $sent = $return->lines()->sole();
        $this->assertFalse($sent->isDevice());
        $this->assertSame([5, 1500, 1500, null, $purchase->id], [$sent->quantity, $sent->unit_cost, $sent->stock_cost, $sent->previous_status, $sent->purchase_id]);
        $this->assertSame(-5, StockMovement::withoutGlobalScopes()->where('type', MovementType::RetourFournisseur)->sole()->quantity);

        // Un autre arrivage remplit le stock, pas le droit de renvoyer sur la première facture.
        [$second] = $this->boughtAccessory($chargeur, 20, 3000);
        $this->assertSame(21, $product->fresh()->quantity);
        $this->assertRefused('accessories.0.quantity', fn () => $this->sendBack(accessories: $line(6)));
        // Deux lignes sur la même facture se cumulent.
        $this->assertRefused('accessories.1.quantity', fn () => $this->sendBack(accessories: [...$line(3), ...$line(3)]));
        $this->assertSame([5, 20], [SendSupplierReturn::returnable($purchase, $product->fresh()), SendSupplierReturn::returnable($second, $product->fresh())]);

        // Prix d'achat de la facture, coût moyen du moment.
        $sent = $this->sendBack(accessories: $line(1, $second))->lines()->sole();
        $this->assertSame([3000, $product->fresh()->average_cost], [$sent->unit_cost, $sent->stock_cost]);
        $this->assertNotSame(3000, $sent->stock_cost);

        // Facture d'une autre boutique, ou d'un autre fournisseur.
        [$elsewhere] = $this->boughtAccessory($chargeur, 10, 1500, ['shop_id' => $this->b->id]);
        $message = $this->assertRefused('accessories.0.purchase_id', fn () => $this->sendBack(accessories: $line(1, $elsewhere)));
        $this->assertStringNotContainsString('Ville Beta', $message);
        $this->assertRefused('accessories.0.purchase_id', fn () => $this->sendBack(accessories: $line(1, $elsewhere), actor: $this->patron));
        $this->assertRefused('accessories.0.purchase_id', fn () => $this->sendBack(accessories: $line(1), overrides: ['supplier_id' => $this->supplier()->id]));
        $this->assertQuantitiesMatchMovements();
    }

    /** Acheté − (en attente + mis en avoir + jeté) ; remplacé, ou refusé et remis en stock : de nouveau renvoyable. */
    public function test_quantite_renvoyable_selon_les_reponses(): void
    {
        [$purchase, $product] = $this->boughtAccessory(Accessory::factory()->create(), 10, 1500);
        $line = $this->sendBack(accessories: [['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 4]])->lines()->sole();
        $product->update(['quantity' => 50]); // le stock n'est pas la limite ici

        foreach ([
            [null, false, 6], [SupplierReturnOutcome::Avoir, false, 6], [SupplierReturnOutcome::Refuse, true, 6],
            [SupplierReturnOutcome::Refuse, false, 10], [SupplierReturnOutcome::Remplacement, false, 10],
        ] as [$outcome, $scrapped, $expected]) {
            $line->update(['outcome' => $outcome, 'scrapped' => $scrapped]);
            $this->assertSame($expected, SendSupplierReturn::returnable($purchase, $product->fresh()), $outcome?->value ?? 'en attente');
        }
    }

    public function test_garantie_depassee_avertit_sans_bloquer(): void
    {
        $late = $this->boughtDevice(purchase: ['purchased_on' => '2026-11-22', 'warranty_days' => 30]);
        $lastDay = $this->boughtDevice(purchase: ['purchased_on' => '2026-11-23', 'warranty_days' => 30]);
        $none = $this->boughtDevice(purchase: ['warranty_days' => 0]);

        $return = $this->sendBack([$late->imei, $lastDay->imei, $none->imei]);

        $expected = ["{$late->imei} : hors garantie depuis le 22/12/2026", "{$none->imei} : sans garantie fournisseur"];
        $this->assertSame($expected, SendSupplierReturn::warnings($return));

        // Un accessoire porte son nom ; le patron lit la garantie même s'il consulte une autre boutique que celle de l'achat.
        [$purchase, $product] = $this->boughtAccessory(Accessory::factory()->create(['name' => 'Coque']), 2, 500);
        $this->assertSame(['Coque : sans garantie fournisseur'], SendSupplierReturn::warnings(
            $this->sendBack(accessories: [['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 1]])));
        $this->actingAs($this->patron)->withSession([ShopContext::SESSION_KEY => $this->b->id]);
        $this->assertSame($expected, SendSupplierReturn::warnings($return->fresh()));
    }

    public function test_annulation(): void
    {
        $device = $this->boughtDevice(['status' => DeviceStatus::AReparer]);
        $chargeur = Accessory::factory()->create();
        [$purchase, $product] = $this->boughtAccessory($chargeur, 10, 1500);
        $accessories = [['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 4]];
        $return = $this->sendBack([$device->imei], $accessories);
        // Le coût moyen a changé entre-temps : le retour en stock ne le recalcule pas.
        $this->boughtAccessory($chargeur, 6, 3000);
        $cost = $product->fresh()->average_cost;
        $ledger = SupplierLedgerEntry::withoutGlobalScopes()->count();

        $cancelled = $this->cancel($return);

        $this->assertSame([SupplierReturnStatus::Annule, $this->gerantA->id], [$cancelled->status, $cancelled->cancelled_by]);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertFalse($cancelled->lines()->first()->isPending());
        $this->assertSame(DeviceStatus::AReparer, $device->fresh()->status);
        $this->assertSame([16, $cost], [$product->fresh()->quantity, $product->fresh()->average_cost]);
        $this->assertSame([-1, -4, 1, 4], StockMovement::withoutGlobalScopes()->where('type', MovementType::RetourFournisseur)->orderBy('id')->pluck('quantity')->all());
        $this->assertSame($ledger, SupplierLedgerEntry::withoutGlobalScopes()->count());
        $this->assertSame(1, Activity::withoutGlobalScopes()->where('description', 'Retour annulé')->where('shop_id', $this->a->id)->count());
        $this->assertQuantitiesMatchMovements();

        // Une seule fois ; puis l'IMEI et la quantité entière sont de nouveau renvoyables.
        $this->assertRefused('return', fn () => $this->cancel($return));
        $this->assertSame('ABG-R0002', $this->sendBack([$device->imei], [['quantity' => 10] + $accessories[0]])->number);
    }

    public function test_annulation_refusee_apres_une_reponse(): void
    {
        $return = $this->sendBack([$this->boughtDevice()->imei, $this->boughtDevice()->imei]);
        $return->lines()->first()->update(['outcome' => SupplierReturnOutcome::Avoir]);

        $this->assertFalse(CancelSupplierReturn::allowed($this->patron, $return));
        $this->assertRefused('return', fn () => $this->cancel($return));
    }

    public function test_droits(): void
    {
        $device = $this->boughtDevice();
        $this->assertTrue(SendSupplierReturn::allowed($this->gerantA));
        $this->assertTrue(SendSupplierReturn::allowed($this->gerantA, $this->a->id));
        $this->assertFalse(SendSupplierReturn::allowed($this->gerantA, $this->b->id));
        $this->assertFalse(SendSupplierReturn::allowed($this->vendeurA, $this->a->id));
        $this->assertTrue(SendSupplierReturn::allowed($this->patron, $this->b->id));

        foreach ([[$this->vendeurA, $this->a], [$this->gerantB, $this->a]] as [$actor, $shop]) {
            try {
                $this->sendBack([$device->imei], actor: $actor, overrides: ['shop_id' => $shop->id]);
                $this->fail('Envoi refusé attendu.');
            } catch (AuthorizationException) {
                $this->assertSame(0, SupplierReturn::withoutGlobalScopes()->count());
            }
        }

        $return = $this->sendBack([$device->imei]);
        $this->assertTrue(CancelSupplierReturn::allowed($this->gerantA, $return));
        foreach ([$this->vendeurA, $this->gerantB] as $actor) {
            $this->assertFalse(CancelSupplierReturn::allowed($actor, $return));
        }
        // Un gérant ne lit pas les retours d'une autre boutique.
        $this->actAs($this->gerantB);
        $this->assertSame(0, SupplierReturn::count());
    }

    public function test_double_envoi(): void
    {
        $device = $this->boughtDevice();
        $key = (string) Str::uuid();

        $one = $this->sendBack([$device->imei], overrides: ['idempotency_key' => $key]);
        $two = $this->sendBack([$device->imei], overrides: ['idempotency_key' => $key]);

        $this->assertTrue($one->is($two));
        $this->assertSame(1, SupplierReturn::withoutGlobalScopes()->count());
        $this->assertSame(1, SupplierReturnLine::count());
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('type', MovementType::RetourFournisseur)->count());

        // Le jeton d'une autre boutique ne donne jamais accès à son retour.
        $this->expectException(AuthorizationException::class);
        $this->sendBack([$device->imei], actor: $this->gerantB, overrides: ['idempotency_key' => $key]);
    }

    public function test_retour_vide_refuse(): void
    {
        [$purchase, $product] = $this->boughtAccessory(Accessory::factory()->create(), 10, 1500);

        $this->assertRefused('imeis', fn () => $this->sendBack());
        $this->assertRefused('imeis', fn () => $this->sendBack(accessories: [['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 0]]));
    }

    public function test_motif_obligatoire(): void
    {
        $device = $this->boughtDevice();

        foreach (['  ', str_repeat('a', 256)] as $reason) {
            $this->assertRefused('reason', fn () => $this->sendBack([$device->imei], overrides: ['reason' => $reason]));
        }
    }

    public function test_fournisseur_archive_refuse(): void
    {
        $device = $this->boughtDevice();
        $this->grossiste->update(['archived_at' => now()]);

        $this->assertRefused('supplier_id', fn () => $this->sendBack([$device->imei]));
    }

    public function test_inventaire_ouvert_bloque_envoi_et_annulation(): void
    {
        $sent = $this->boughtDevice();
        $device = $this->boughtDevice();
        $return = $this->sendBack([$sent->imei]);
        $inventory = $this->openInventory($this->a);

        $this->assertRefused('shop', fn () => $this->sendBack([$device->imei]));
        $this->assertRefused('shop', fn () => $this->cancel($return));

        // Seule la boutique qui renvoie compte : l'inventaire de celle qui a acheté ne bloque rien.
        $inventory->update(['status' => InventoryStatus::Annule]);
        $this->transferToB($device->imei);
        $this->openInventory($this->a);
        $fromB = $this->sendBack([$device->imei], actor: $this->patron, overrides: ['shop_id' => $this->b->id]);
        $this->assertSame(SupplierReturnStatus::Annule, $this->cancel($fromB, $this->patron)->status);
    }

    public function test_alerte_apres_le_delai(): void
    {
        $return = $this->sendBack([$this->boughtDevice()->imei]);
        $cancelled = $this->cancel($this->sendBack([$this->boughtDevice()->imei]));

        $this->travel(13)->days();
        $this->assertFalse($return->isAlert());
        $this->assertSame(0, SupplierReturn::alert()->count());

        $this->travel(1)->days();
        $this->assertTrue($return->isAlert());
        $this->assertFalse($cancelled->isAlert());
        $this->assertSame([$return->id], SupplierReturn::alert()->pluck('id')->all());

        app(Settings::class)->set('retour_fournisseur_alerte_jours', 15);
        $this->assertFalse($return->isAlert());
        $this->assertSame(0, SupplierReturn::alert()->count());
    }

    public function test_archivage_du_fournisseur_refuse_avec_un_retour_en_cours(): void
    {
        $purchase = $this->purchaseOf($this->grossiste, 95000);
        $this->payOutside($purchase, 95000); // compte soldé : seul le retour s'oppose à l'archivage
        $return = $this->sendBack([Device::withoutGlobalScopes()->sole()->imei]);

        // Le patron consulte l'autre boutique : le retour compte quand même.
        $this->actAs($this->patron);
        $archive = fn () => $this->withSession([ShopContext::SESSION_KEY => $this->b->id])->patch("/fournisseurs/{$this->grossiste->id}/archiver");
        $archive()->assertSessionHasErrors('general');
        $this->assertFalse($this->grossiste->fresh()->isArchived());

        $this->cancel($return);
        $this->actAs($this->patron);
        $archive()->assertSessionHasNoErrors();
        $this->assertTrue($this->grossiste->fresh()->isArchived());
    }

    public function test_imei_rendu_rouvert_par_un_arrivage(): void
    {
        $returned = Device::factory()->for($this->b)->create(['status' => DeviceStatus::Rendu, 'sale_price' => 150000]);
        $buy = fn (string $imei) => $this->purchaseOf($this->grossiste, 0, ['devices' => [[
            'phone_model_id' => $returned->phone_model_id, 'imei' => $imei, 'condition' => 'neuf', 'acquisition_cost' => 80000,
        ]]]);

        $purchase = $buy($returned->imei);

        $device = Device::withoutGlobalScopes()->sole();
        $this->assertSame([$returned->id, $this->a->id, DeviceStatus::EnStock, 80000, null, $purchase->id],
            [$device->id, $device->shop_id, $device->status, $device->acquisition_cost, $device->sale_price, $device->purchase_id]);

        // Encore chez le fournisseur : pas de réouverture.
        $device->update(['status' => DeviceStatus::RetourFournisseur]);
        $this->assertRefused('devices.0.imei', fn () => $buy($returned->imei));
    }
}
