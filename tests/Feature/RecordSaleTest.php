<?php

namespace Tests\Feature;

use App\Actions\Stock\SetDevicePrice;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsSales;
use Tests\TestCase;

class RecordSaleTest extends TestCase
{
    use BuildsSales, RefreshDatabase;

    private Device $phone;

    private Product $cable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->phone = $this->deviceIn($this->a);
        $this->cable = $this->productIn($this->a);
    }

    private function cash(int $amount): array
    {
        return [['method' => 'especes', 'amount' => $amount]];
    }

    /** Un appareil + deux accessoires = 256 000. */
    private function basket(array $extra = []): array
    {
        return $extra + [
            'imeis' => [$this->phone->imei],
            'accessories' => [['product_id' => $this->cable->id, 'quantity' => 2]],
        ];
    }

    private function expectRule(string $field, callable $fn, ?string $mustNotContain = null): void
    {
        try {
            $fn();
            $this->fail('Une règle de vente aurait dû refuser.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($field, $e->errors, json_encode($e->errors));
            if ($mustNotContain !== null) {
                $this->assertStringNotContainsString($mustNotContain, implode(' ', $e->errors));
            }
        }
    }

    public function test_vente_payee_sort_le_stock(): void
    {
        $sale = $this->sell($this->basket(['payments' => $this->cash(256000)]));

        $this->assertSame(SaleStatus::Payee, $sale->status);
        $this->assertSame('ABG-V00001', $sale->number);
        $this->assertNotNull($sale->paid_at);
        $this->assertSame($this->vendeurA->id, $sale->seller_id);
        $this->assertSame(DeviceStatus::Vendu, $this->phone->fresh()->status);
        $this->assertSame(8, $this->cable->fresh()->quantity);

        $movements = StockMovement::where('type', MovementType::Vente)->get();
        $this->assertCount(2, $movements);
        $this->assertTrue($movements->every(fn ($m) => $m->document_type === 'sale' && $m->document_id === $sale->id));
        $this->assertSame([-2, -1], $movements->pluck('quantity')->sort()->values()->all());

        $payment = $sale->payments()->sole();
        $this->assertSame(PaymentKind::Encaissement, $payment->kind);
        $this->assertSame(256000, $payment->amount);
        $this->assertSame($sale->total, $sale->netPaid());
    }

    public function test_prix_et_cout_copies_sur_la_ligne(): void
    {
        $this->phone->update(['repair_cost' => 5000]);
        $sale = $this->sell(['imeis' => [$this->phone->imei], 'payments' => $this->cash(250000)]);

        $line = $sale->items()->sole();
        $this->assertSame(250000, $line->unit_price);
        $this->assertSame(205000, $line->unit_cost);

        $other = $this->deviceIn($this->a, ['phone_model_id' => $this->phone->phone_model_id]);
        $this->actAs($this->patron);
        app(SetDevicePrice::class)->handle($this->patron, $other, 300000, false);

        $this->assertSame(250000, $line->fresh()->unit_price);
        $this->assertSame(205000, $line->fresh()->unit_cost);
    }

    public function test_remise_sous_le_plafond_repartie(): void
    {
        $sale = $this->sell($this->basket(['discount' => 10000, 'payments' => $this->cash(246000)]));

        $this->assertSame(SaleStatus::Payee, $sale->status);
        $this->assertSame(246000, $sale->total);
        $this->assertSame([9766, 234], $sale->items()->orderBy('id')->pluck('discount_share')->all());

        $log = Activity::where('log_name', 'vente')->where('description', 'Remise accordée')->sole();
        $this->assertSame(10000, $log->properties['amount']);
        $this->assertSame($this->vendeurA->id, $log->causer_id);
        $this->assertSame($this->a->id, $log->shop_id);
    }

    public function test_remise_au_dessus_du_plafond_met_en_attente(): void
    {
        $sale = $this->sell($this->basket(['discount' => 20000, 'payments' => $this->cash(236000)]));

        $this->assertSame(SaleStatus::EnAttente, $sale->status);
        $this->assertNull($sale->number);
        $this->assertNull($sale->validated_by);
        $this->assertSame(DeviceStatus::Reserve, $this->phone->fresh()->status);
        $this->assertSame(DeviceStatus::EnStock, $sale->items()->where('item_type', 'device')->sole()->previous_status);
        $this->assertSame(8, $this->cable->fresh()->quantity);
        $this->assertSame(2, StockMovement::where('type', MovementType::Vente)->where('document_id', $sale->id)->count());
        $this->assertSame(0, Payment::count());
    }

    public function test_auteur_avec_droit_de_valider_valide_d_office(): void
    {
        $sale = $this->sell($this->basket(['discount' => 20000, 'payments' => $this->cash(236000)]), $this->gerantA);

        $this->assertSame(SaleStatus::Payee, $sale->status);
        $this->assertSame($this->gerantA->id, $sale->validated_by);
        $this->assertNotNull($sale->validated_at);
        $this->assertSame('ABG-V00001', $sale->number);
        $this->assertSame(DeviceStatus::Vendu, $this->phone->fresh()->status);
        $this->assertSame(1, Activity::where('description', 'Remise validée')->count());
    }

    public function test_remise_sans_droit_refusee(): void
    {
        $this->vendeurA->revokePermissionTo('remises.accorder');

        $this->expectRule('discount', fn () => $this->sell($this->basket(['discount' => 1000, 'payments' => $this->cash(255000)])));
        $this->assertSame(0, Sale::withoutGlobalScopes()->count());
    }

    public function test_remise_superieure_au_total_refusee(): void
    {
        $this->expectRule('discount', fn () => $this->sell($this->basket(['discount' => 300000]), $this->gerantA));
    }

    public function test_imei_vendu_une_seule_fois(): void
    {
        $this->sell(['imeis' => [$this->phone->imei], 'payments' => $this->cash(250000)]);

        $this->expectRule('imeis.0', fn () => $this->sell(['imeis' => [$this->phone->imei], 'payments' => $this->cash(250000)]));
        $this->assertSame(1, Sale::withoutGlobalScopes()->count());
    }

    public function test_imei_saisi_deux_fois_refuse(): void
    {
        $this->expectRule('imeis.1', fn () => $this->sell(['imeis' => [$this->phone->imei, $this->phone->imei]]));
    }

    public function test_appareil_reserve_en_transit_perdu_refuse(): void
    {
        foreach ([DeviceStatus::Reserve, DeviceStatus::EnTransit, DeviceStatus::Perdu] as $status) {
            $device = $this->deviceIn($this->a, ['status' => $status]);
            try {
                $this->sell(['imeis' => [$device->imei], 'payments' => $this->cash(250000)]);
                $this->fail('Refus attendu pour '.$status->value);
            } catch (StockRuleViolation $e) {
                $this->assertStringContainsString($status->label(), $e->errors['imeis.0']);
            }
        }
    }

    public function test_imei_d_une_autre_boutique_refuse_sans_la_nommer(): void
    {
        $other = $this->deviceIn($this->b);

        $this->expectRule('imeis.0', fn () => $this->sell(['imeis' => [$other->imei], 'payments' => $this->cash(250000)]), 'Ville Beta');
        $this->assertSame(DeviceStatus::EnStock, $other->fresh()->status);

        try {
            $this->sell(['imeis' => [$other->imei]]);
            $this->fail('Refus attendu.');
        } catch (StockRuleViolation $e) {
            $this->assertStringContainsString('introuvable dans le stock de cette boutique', $e->errors['imeis.0']);
        }
    }

    public function test_appareil_neuf_sans_prix_refuse(): void
    {
        $new = Device::factory()->for($this->a)->brandNew()->create(['status' => DeviceStatus::EnStock, 'sale_price' => null]);

        try {
            $this->sell(['imeis' => [$new->imei]]);
            $this->fail('Refus attendu.');
        } catch (StockRuleViolation $e) {
            $this->assertStringContainsString('prix à enregistrer par le patron', mb_strtolower($e->errors['imeis.0']));
        }
    }

    public function test_accessoire_sans_prix_ou_quantite_insuffisante_refuse(): void
    {
        $unpriced = $this->productIn($this->a, null, 5, 1000, null);
        $foreign = $this->productIn($this->b);

        $this->expectRule('accessories.0.product_id', fn () => $this->sell(['accessories' => [['product_id' => $unpriced->id, 'quantity' => 1]]]));
        $this->expectRule('accessories.0.quantity', fn () => $this->sell(['accessories' => [['product_id' => $this->cable->id, 'quantity' => 11]]]));
        $this->expectRule('accessories.0.product_id', fn () => $this->sell(['accessories' => [['product_id' => $foreign->id, 'quantity' => 1]]]));
    }

    public function test_client_obligatoire_avec_un_appareil(): void
    {
        $this->expectRule('customer_id', fn () => $this->sell(['imeis' => [$this->phone->imei], 'customer_id' => null, 'payments' => $this->cash(250000)]));
    }

    public function test_accessoires_seuls_sans_client(): void
    {
        $sale = $this->sell(['customer_id' => null, 'accessories' => [['product_id' => $this->cable->id, 'quantity' => 1]], 'payments' => $this->cash(3000)]);

        $this->assertNull($sale->customer_id);
        $this->assertSame(SaleStatus::Payee, $sale->status);
    }

    public function test_client_archive_refuse(): void
    {
        $archived = Customer::factory()->create(['archived_at' => now()]);

        $this->expectRule('customer_id', fn () => $this->sell(['imeis' => [$this->phone->imei], 'customer_id' => $archived->id, 'payments' => $this->cash(250000)]));
    }

    public function test_paiement_different_du_total_refuse(): void
    {
        $this->expectRule('payments', fn () => $this->sell(['imeis' => [$this->phone->imei], 'payments' => $this->cash(249999)]));
        $this->expectRule('payments', fn () => $this->sell(['imeis' => [$this->phone->imei], 'payments' => []]));
        $this->assertSame(DeviceStatus::EnStock, $this->phone->fresh()->status);
        $this->assertSame(0, Sale::withoutGlobalScopes()->count());
    }

    public function test_mobile_money_sans_reference_ou_reseau_refuse(): void
    {
        $this->expectRule('payments.0.reference', fn () => $this->sell([
            'imeis' => [$this->phone->imei],
            'payments' => [['method' => 'mobile_money', 'network' => 'wave', 'reference' => '', 'amount' => 250000]],
        ]));
        $this->expectRule('payments.0.network', fn () => $this->sell([
            'imeis' => [$this->phone->imei],
            'payments' => [['method' => 'mobile_money', 'network' => null, 'reference' => 'TX1', 'amount' => 250000]],
        ]));
    }

    public function test_paiement_en_deux_parts(): void
    {
        $sale = $this->sell($this->basket(['payments' => [
            ['method' => 'especes', 'amount' => 200000],
            ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'TX123', 'amount' => 56000],
        ]]));

        $this->assertCount(2, $sale->payments);
        $this->assertSame(256000, (int) $sale->payments->sum('amount'));
        $this->assertSame('TX123', $sale->payments->firstWhere('method.value', 'mobile_money')->reference);
    }

    public function test_total_nul_sans_paiement_accepte(): void
    {
        $sale = $this->sell(['imeis' => [$this->phone->imei], 'discount' => 250000, 'payments' => []], $this->gerantA);

        $this->assertSame(SaleStatus::Payee, $sale->status);
        $this->assertSame(0, $sale->total);
        $this->assertSame(0, $sale->payments()->count());
    }

    public function test_jeton_deja_utilise_renvoie_la_meme_vente(): void
    {
        $key = (string) Str::uuid();
        $data = $this->basket(['idempotency_key' => $key, 'payments' => $this->cash(256000)]);

        $first = $this->sell($data);
        $second = $this->sell($data);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Sale::withoutGlobalScopes()->count());
        $this->assertSame(8, $this->cable->fresh()->quantity);
        $this->assertSame(1, Payment::count());
    }

    public function test_jeton_utilise_renvoie_la_vente_meme_si_l_appareil_est_deja_vendu(): void
    {
        $data = ['imeis' => [$this->phone->imei], 'idempotency_key' => (string) Str::uuid(), 'payments' => $this->cash(250000)];

        $first = $this->sell($data);

        $this->assertSame(DeviceStatus::Vendu, $this->phone->fresh()->status);
        $this->assertSame($first->id, $this->sell($data)->id);
    }

    public function test_etiquette_de_l_appareil_porte_l_imei(): void
    {
        $sale = $this->sell(['imeis' => [$this->phone->imei], 'payments' => $this->cash(250000)]);

        $this->assertStringContainsString($this->phone->imei, $sale->items()->sole()->label);
    }

    public function test_numeros_par_boutique(): void
    {
        $deviceB = $this->deviceIn($this->b);
        $second = $this->deviceIn($this->a);
        $third = $this->deviceIn($this->a);

        $one = $this->sell(['imeis' => [$this->phone->imei], 'payments' => $this->cash(250000)]);
        $pending = $this->sell(['imeis' => [$second->imei], 'discount' => 20000]);
        $two = $this->sell(['imeis' => [$third->imei], 'payments' => $this->cash(250000)]);
        $other = $this->sell(['imeis' => [$deviceB->imei], 'payments' => $this->cash(250000)], $this->vendeurB);

        $this->assertSame('ABG-V00001', $one->number);
        $this->assertNull($pending->number);
        $this->assertSame('ABG-V00002', $two->number);
        $this->assertSame('BBB-V00001', $other->number);
    }

    public function test_vendeur_d_une_autre_boutique_refuse(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->sell(['shop_id' => $this->b->id, 'imeis' => [$this->phone->imei], 'payments' => $this->cash(250000)], $this->vendeurA);
    }

    public function test_patron_vend_dans_la_boutique_donnee(): void
    {
        $sale = $this->sell(['shop_id' => $this->a->id, 'imeis' => [$this->phone->imei], 'payments' => $this->cash(250000)], $this->patron);

        $this->assertSame($this->a->id, $sale->shop_id);
        $this->assertSame($this->a->id, $sale->payments()->sole()->shop_id);
    }

    public function test_vente_possible_pendant_un_inventaire_ouvert(): void
    {
        Inventory::factory()->create(['shop_id' => $this->a->id]);

        $sale = $this->sell($this->basket(['payments' => $this->cash(256000)]));

        $this->assertSame(SaleStatus::Payee, $sale->status);
    }

    public function test_quantite_egale_somme_des_mouvements(): void
    {
        $this->sell(['accessories' => [['product_id' => $this->cable->id, 'quantity' => 3]], 'payments' => $this->cash(9000)]);
        $this->sell(['accessories' => [['product_id' => $this->cable->id, 'quantity' => 2]], 'discount' => 5000]);

        $this->assertSame(5, $this->cable->fresh()->quantity);
        $this->assertQuantitiesMatchMovements();
    }

    public function test_aucune_ecriture_quand_la_vente_est_refusee(): void
    {
        try {
            $this->sell(['accessories' => [['product_id' => $this->cable->id, 'quantity' => 2]], 'imeis' => ['350000000000000'], 'payments' => $this->cash(1)]);
            $this->fail('Refus attendu.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('imeis.0', $e->errors);
        }

        $this->assertSame(10, $this->cable->fresh()->quantity);
        $this->assertSame(0, StockMovement::where('type', MovementType::Vente)->count());
    }
}
