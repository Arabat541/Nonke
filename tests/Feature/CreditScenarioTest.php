<?php

namespace Tests\Feature;

use App\Enums\CreditState;
use App\Enums\DeviceStatus;
use App\Models\CashMovement;
use App\Models\CreditPlan;
use App\Models\Device;
use App\Models\StockMovement;
use App\Support\CreditMessages;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\TestCase;

/** Preuve de fin d'étape 8 : un crédit suivi jusqu'à son dernier paiement, par les écrans, au franc près. */
class CreditScenarioTest extends TestCase
{
    use BuildsCredits, RefreshDatabase;

    public function test_un_credit_jusqu_au_dernier_franc(): void
    {
        Storage::fake('local');
        $this->travelTo('2026-12-23 10:00:00');
        $this->setUpSales();
        $device = $this->creditDevice($this->a);
        $pay = fn (CreditPlan $plan, int $amount) => $this->post(route('credits.pay', $plan), [
            'amount' => $amount, 'payments' => $this->cash($amount), 'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        // Le vendeur photographie la pièce, prépare, imprime, fait signer et encaisse l'acompte.
        $this->actAs($this->vendeurA);
        $this->postJson(route('clients.pieces.store', $this->customer), ['type' => 'cni', 'number' => 'CI-1', 'issued_on' => '2022-01-10',
            'expires_on' => '2032-01-09', 'photo' => UploadedFile::fake()->image('p.jpg')])->assertCreated();
        $this->post(route('credits.store'), ['address' => 'Quartier Commerce'] + $this->creditData($device))->assertSessionHasNoErrors();
        $plan = CreditPlan::sole();
        $this->assertSame(DeviceStatus::Reserve, $device->fresh()->status);
        $this->assertSame(0, $this->drawer($this->a)['especes']);
        $this->get(route('credits.contract', $plan))->assertOk();
        $this->post(route('credits.sign', $plan), ['payments' => $this->cash(60000), 'photos' => [UploadedFile::fake()->image('c.jpg')]])->assertSessionHasNoErrors();
        $this->assertSame(DeviceStatus::Vendu, $device->fresh()->status);
        $this->assertSame([60000, 90000], [$this->drawer($this->a)['especes'], $plan->fresh()->balance()]);

        // Première échéance payée à temps.
        $this->travelTo('2027-01-23 10:00:00');
        $pay($plan, 30000);
        $this->assertSame([60000, 0], [$plan->fresh()->balance(), $plan->fresh()->penaltiesDue()]);

        // Deuxième oubliée : 1 % de 30 000 F, relance, puis versement partiel (pénalité d'abord).
        $this->travelTo('2027-03-05 10:00:00');
        $this->assertSame([10, 300], [$plan->fresh()->daysLate(), $plan->fresh()->penaltiesDue()]);
        $this->get(route('credits.index'))->assertSee('ABG-C0001')->assertSee('https://wa.me/225'.$this->customer->phone, false);
        $this->assertStringContainsString('30 300', preg_replace('/\s/u', ' ', CreditMessages::reminder($plan->fresh())));
        $pay($plan, 10300);
        $this->assertSame([50000, 0], [$plan->fresh()->balance(), $plan->fresh()->penaltiesDue()]);

        // Deuxième mois commencé : 1 % des 20 000 F restants. La troisième échéance est encore dans le délai de grâce.
        $this->travelTo('2027-03-24 10:00:00');
        $this->assertSame(50200, $plan->fresh()->owed());
        $this->post(route('credits.pay', $plan), ['amount' => 50201, 'payments' => $this->cash(50201), 'idempotency_key' => (string) Str::uuid()])->assertSessionHasErrors('amount');
        $pay($plan, 50200);
        $this->get(route('credits.settled', $plan))->assertOk();

        $plan->refresh();
        $this->assertSame([CreditState::Solde, 0, 0], [$plan->state, $plan->balance(), $plan->owed()]);
        // Caisse : le prix entier plus 500 F de pénalités ; le téléphone est sorti une seule fois.
        $this->assertSame(150500, $this->drawer($this->a)['especes']);
        $this->assertSame(150500, (int) CashMovement::withoutGlobalScopes()->sum('amount'));
        $this->assertSame(0, (int) StockMovement::withoutGlobalScopes()->where('item_type', 'device')->where('item_id', $device->id)->where('type', 'vente')->sum('quantity') + 1);
        $this->assertNull(CreditPlan::unpaidOn($device));
        $this->assertCreditsHold();
    }

    public function test_demo_seeder_cree_un_credit_par_etat(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $plans = CreditPlan::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame([CreditState::Solde, CreditState::EnCours, CreditState::EnCours, CreditState::EnPreparation], $plans->pluck('state')->all());
        $this->assertSame([false, true, false, false], $plans->map(fn ($p) => $p->isRunning() && $p->isLate())->all());
        $this->assertGreaterThan(0, $plans[1]->penaltiesDue());
        $this->assertTrue($plans[3]->awaitsSignature() && $plans[3]->isContractOfToday());
        $this->assertSame(DeviceStatus::Reserve, Device::withoutGlobalScopes()->find($plans[3]->device_id)->status);
        $this->assertCreditsHold();
    }
}
