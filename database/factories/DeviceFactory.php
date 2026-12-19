<?php

namespace Database\Factories;

use App\Enums\DeviceCondition;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\PhoneModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Device>
 */
class DeviceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'phone_model_id' => PhoneModel::factory(),
            'imei' => fake()->unique()->numerify('35#############'),
            'condition' => DeviceCondition::Occasion,
            'status' => DeviceStatus::EnStock,
            'origin' => DeviceOrigin::Achat,
            'acquisition_cost' => 95000,
            'repair_cost' => 0,
            'sale_price' => null,
        ];
    }

    public function sold(): static
    {
        return $this->state(['status' => DeviceStatus::Vendu]);
    }

    public function brandNew(): static
    {
        return $this->state(['condition' => DeviceCondition::Neuf]);
    }
}
