<?php

namespace Tests\Feature;

use App\Actions\Stock\CorrectDevice;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LostDeviceTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    private User $patron;

    private User $gerant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->shop = Shop::factory()->create();
        $this->patron = User::factory()->patron()->create();
        $this->gerant = User::factory()->gerant($this->shop)->create();
    }

    private function device(DeviceStatus $status): Device
    {
        return Device::factory()->for($this->shop)->create(['status' => $status, 'sale_price' => 100000]);
    }

    public function test_un_appareil_perdu_n_est_pas_vendable(): void
    {
        $this->assertFalse($this->device(DeviceStatus::Perdu)->isSellable());
        $this->assertSame('Perdu', DeviceStatus::Perdu->label());
    }

    public function test_le_patron_retrouve_un_appareil_perdu(): void
    {
        $device = $this->device(DeviceStatus::Perdu);

        $this->actingAs($this->patron)
            ->patch("/appareils/{$device->id}/retrouve", ['reason' => 'Retrouvé en réserve'])
            ->assertRedirect("/appareils/{$device->id}");

        $this->assertSame(DeviceStatus::EnStock, $device->fresh()->status);
        $movement = StockMovement::withoutGlobalScopes()->where('item_id', $device->id)->sole();
        $this->assertSame(MovementType::Ajustement, $movement->type);
        $this->assertSame(0, $movement->quantity);
        $this->assertSame('Retrouvé en réserve', $movement->reason);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('log_name', 'stock')->where('subject_id', $device->id)->exists());
    }

    public function test_le_gerant_ne_peut_pas_marquer_retrouve(): void
    {
        $device = $this->device(DeviceStatus::Perdu);

        $this->actingAs($this->gerant)
            ->patch("/appareils/{$device->id}/retrouve", ['reason' => 'x'])
            ->assertForbidden();
    }

    public function test_retrouve_refuse_si_pas_perdu(): void
    {
        $device = $this->device(DeviceStatus::EnStock);

        $this->actingAs($this->patron)
            ->patch("/appareils/{$device->id}/retrouve", ['reason' => 'x'])
            ->assertSessionHasErrors('reason');
        $this->assertSame(0, StockMovement::withoutGlobalScopes()->count());
    }

    public function test_motif_obligatoire(): void
    {
        $device = $this->device(DeviceStatus::Perdu);

        $this->actingAs($this->patron)
            ->patch("/appareils/{$device->id}/retrouve", ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->assertSame(DeviceStatus::Perdu, $device->fresh()->status);
    }

    public function test_correction_refusee_pour_un_appareil_en_transit(): void
    {
        $this->assertFalse(CorrectDevice::allowed($this->patron, $this->device(DeviceStatus::EnTransit)));
    }

    public function test_filtre_perdu_du_stock(): void
    {
        $lost = $this->device(DeviceStatus::Perdu);
        $lost->update(['imei' => '111111111111111']);

        $this->actingAs($this->patron)->get('/stock')->assertOk()->assertDontSee('111111111111111');
        $this->get('/stock?statut=perdu')->assertOk()->assertSee('111111111111111');
    }

    public function test_bouton_retrouve_sur_la_fiche_du_patron(): void
    {
        $device = $this->device(DeviceStatus::Perdu);

        $this->actingAs($this->patron)->get("/appareils/{$device->id}")->assertSee('Appareil retrouvé');
        $this->actingAs($this->gerant)->get("/appareils/{$device->id}")->assertDontSee('Appareil retrouvé');
    }
}
