<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Driver;
use App\Models\DriverPayoutAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for a payout account (tracker G-121): an M-Pesa number waiting
 * for review; verified() makes it the one in use.
 *
 * @extends Factory<DriverPayoutAccount>
 */
class DriverPayoutAccountFactory extends Factory
{
    protected $model = DriverPayoutAccount::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'driver_id' => Driver::factory(),
            'method' => 'mobile_money',
            'network' => 'mpesa',
            'details' => ['phone' => '+243810004521', 'holder_name' => 'Jean Mukendi'],
            'label' => 'M-Pesa ••• 4521',
            'status' => 'pending',
            'submitted_at' => now(),
            'usable_from' => now()->addHours(24),
        ];
    }

    /** Checked and past its 24 hours: the account in use. */
    public function verified(): static
    {
        return $this->state(fn (): array => [
            'status' => 'verified',
            'submitted_at' => now()->subDays(2),
            'verified_at' => now()->subDay(),
            'usable_from' => now()->subDay(),
        ]);
    }
}
