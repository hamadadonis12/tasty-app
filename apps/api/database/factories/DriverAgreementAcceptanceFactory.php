<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Driver;
use App\Models\DriverAgreement;
use App\Models\DriverAgreementAcceptance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for a driver accepting a version of the agreement (G-121).
 *
 * @extends Factory<DriverAgreementAcceptance>
 */
class DriverAgreementAcceptanceFactory extends Factory
{
    protected $model = DriverAgreementAcceptance::class;

    public function definition(): array
    {
        return [
            'driver_id' => Driver::factory(),
            'driver_agreement_id' => DriverAgreement::factory()->published(),
            'accepted_at' => now(),
            'ip_address' => '197.157.0.10',
            'user_agent' => 'TastyLife Driver/1.0',
        ];
    }
}
