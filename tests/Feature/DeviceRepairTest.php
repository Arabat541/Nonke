<?php

namespace Tests\Feature;

use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\Stock\CorrectDevice;
use App\Actions\Stock\FinishDeviceRepair;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\DeviceRepair;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTradeIns;
use Tests\TestCase;

/** Fin de réparation d'un appareil « à réparer » : statut, prix de revient, caisse. */
class DeviceRepairTest extends TestCase
{
    use BuildsTradeIns, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        // Le patron seul saisit les réparations par défaut.
        foreach ([$this->gerantA, $this->gerantB] as $gerant) {
            $gerant->givePermissionTo('reparations.saisir_cout');
        }
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 20000);
        $this->cashIn($this->a, CashPlace::Coffre, CashBucket::Wave, 30000);
    }

    private function broken(array $attributes = []): Device
    {
        return $this->deviceIn($this->a, $attributes + ['status' => DeviceStatus::AReparer, 'condition' => 'occasion', 'acquisition_cost' => 100000, 'sale_price' => null]);
    }

    private function finish(Device $device, mixed $cost = 15000, ?CashPlace $place = CashPlace::Tiroir, ?CashBucket $bucket = CashBucket::Especes, ?User $actor = null, ?string $key = null, ?string $reference = null): DeviceRepair
    {
        $actor ??= $this->gerantA;
        $this->actAs($actor);

        return app(FinishDeviceRepair::class)->handle($actor, $device->fresh(), $cost, $place, $bucket, $reference, 'Écran changé', $key ?? (string) Str::uuid());
    }

    private function refused(string $key, callable $do): void
    {
        $before = CashMovement::withoutGlobalScopes()->count();
        try {
            $do();
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey($key, $e->errors, json_encode($e->errors));
            $this->assertSame([0, $before], [DeviceRepair::withoutGlobalScopes()->count(), CashMovement::withoutGlobalScopes()->count()]);

            return;
        }
        $this->fail('Refus attendu.');
    }

    public function test_cout_paye_du_tiroir(): void
    {
        $device = $this->broken(['repair_cost' => 2000]);
        $repair = $this->finish($device);

        $device->refresh();
        $this->assertSame([DeviceStatus::PretAVendre, 17000, 117000, null], [$device->status, $device->repair_cost, $device->costPrice(), $device->sale_price]);
        $line = CashMovement::where('source_type', 'device_repair')->sole();
        $this->assertSame([-15000, CashMovementType::Reparation, CashPlace::Tiroir, $repair->id], [$line->amount, $line->type, $line->place, $line->source_id]);
        $this->assertSame(5000, $this->drawer($this->a)['especes']);
        $this->assertSame(0, StockMovement::where('item_id', $device->id)->where('item_type', 'device')->count());

        $log = Activity::where('log_name', 'stock')->latest('id')->first();
        $this->assertSame(['Réparation terminée', 2000, 17000], [$log->description, $log->properties['old']['repair_cost'], $log->properties['attributes']['repair_cost']]);
    }

    public function test_cout_paye_du_coffre_en_mobile_money(): void
    {
        $device = $this->broken();
        $this->refused('reference', fn () => $this->finish($device, 10000, CashPlace::Coffre, CashBucket::Wave));
        $this->finish($device, 10000, CashPlace::Coffre, CashBucket::Wave, reference: 'W-7');
        $this->assertSame(20000, $this->safe($this->a)['wave']);
    }

    public function test_sans_frais(): void
    {
        $device = $this->broken(['sale_price' => 130000]);
        $repair = $this->finish($device, 0, null, null);

        $this->assertNull($repair->place);
        $this->assertSame([DeviceStatus::PretAVendre, 0, 130000], [$device->fresh()->status, $device->fresh()->repair_cost, $device->fresh()->sale_price]);
        $this->assertSame(0, CashMovement::where('type', CashMovementType::Reparation)->count());
    }

    public function test_refus(): void
    {
        $this->refused('amount', fn () => $this->finish($this->broken(), 20001));
        $this->refused('place', fn () => $this->finish($this->broken(), 100, null, null));
        foreach ([-1, '10.5', 'x', null] as $bad) {
            $this->refused('cost', fn () => $this->finish($this->broken(), $bad));
        }
        foreach ([DeviceStatus::EnStock, DeviceStatus::Vendu, DeviceStatus::Perdu] as $status) {
            $this->refused('device', fn () => $this->finish($this->broken(['status' => $status])));
        }
    }

    public function test_droits(): void
    {
        $device = $this->broken();
        $this->assertThrows(fn () => $this->finish($device, actor: $this->vendeurA), AuthorizationException::class);
        $this->assertThrows(fn () => $this->finish($device, actor: $this->gerantB), AuthorizationException::class);

        $this->vendeurA->givePermissionTo('reparations.saisir_cout');
        $this->assertThrows(fn () => $this->finish($device, 1000, CashPlace::Coffre, CashBucket::Wave, $this->vendeurA, reference: 'W'), AuthorizationException::class);
        $this->finish($device, 1000, actor: $this->vendeurA);
        $this->assertSame(1, DeviceRepair::count());
    }

    public function test_rejeu_apres_un_nouveau_cycle(): void
    {
        $device = $this->broken();
        $key = (string) Str::uuid();
        $first = $this->finish($device, 5000, key: $key);
        $device->fresh()->update(['status' => DeviceStatus::AReparer]);

        $this->assertSame($first->id, $this->finish($device, 9000, key: $key)->id);
        $this->assertSame([DeviceStatus::AReparer, 5000], [$device->fresh()->status, $device->fresh()->repair_cost]);
        $this->assertSame(15000, $this->drawer($this->a)['especes']);

        $this->finish($device, 3000);
        $this->assertSame(8000, $device->fresh()->repair_cost);
    }

    public function test_cout_corrige_par_le_patron(): void
    {
        $device = $this->broken();
        $this->finish($device, 5000);
        $this->actAs($this->patron);
        app(CorrectDevice::class)->handle($this->patron, $device->fresh(), [
            'phone_model_id' => $device->phone_model_id, 'imei' => $device->imei, 'condition' => 'occasion', 'acquisition_cost' => 100000, 'repair_cost' => 4000,
        ]);
        $this->assertSame(104000, $device->fresh()->costPrice());
        $this->assertSame(['repair_cost' => 5000], Activity::withoutGlobalScopes()->where('description', 'Fiche corrigée')->sole()->properties['old']);
    }

    public function test_appareil_revenu_d_un_sav(): void
    {
        $device = $this->deviceIn($this->a);
        $this->sell(['imeis' => [$device->imei], 'warranty_days' => 30, 'payments' => $this->cash(250000)]);
        $sav = app(OpenAfterSale::class)->handle($this->vendeurA, $device->fresh(), 'Panne', (string) Str::uuid());
        $this->actAs($this->gerantA);
        app(RefundAfterSale::class)->handle($this->gerantA, $sav, CashPlace::Tiroir, CashBucket::Especes, null);
        $this->finish($device, 5000);

        $this->assertSame([DeviceStatus::PretAVendre, 205000], [$device->fresh()->status, $device->fresh()->costPrice()]);
    }

    public function test_ecran_et_cout_cache_sans_marges(): void
    {
        $device = $this->broken();
        $url = route('appareils.show', $device);
        $data = ['cost' => 13370, 'place' => 'tiroir', 'bucket' => 'especes', 'idempotency_key' => (string) Str::uuid()];

        $this->actAs($this->vendeurA);
        $this->get($url)->assertOk()->assertDontSee('Terminer la réparation');
        $this->post(route('appareils.reparation', $device), $data)->assertForbidden();

        $this->actAs($this->gerantA);
        $this->get($url)->assertOk()->assertSee('Terminer la réparation');
        $this->post(route('appareils.reparation', $device), ['place' => ''] + $data)->assertSessionHasErrors('place');
        $this->post(route('appareils.reparation', $device), ['cost' => 25000] + $data)->assertSessionHasErrors('amount');
        $this->post(route('appareils.reparation', $device), $data)->assertSessionHasNoErrors()->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Réparation terminée')->assertDontSee(fcfa(13370))->assertDontSee('Terminer la réparation');

        $this->actAs($this->patron);
        $this->get($url)->assertOk()->assertSee(fcfa(13370));
        $this->get(route('journal.index'))->assertOk()->assertSee(fcfa(13370));
    }
}
