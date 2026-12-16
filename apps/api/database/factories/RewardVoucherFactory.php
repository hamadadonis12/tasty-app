<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\RewardVoucher;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for RewardVoucher (points rules): an unused free-delivery
 * voucher for thirty days; tests set what they care about.
 *
 * @extends Factory<RewardVoucher>
 */
class RewardVoucherFactory extends Factory
{
    protected $model = RewardVoucher::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'kind' => RewardVoucher::FREE_DELIVERY,
            'points_spent' => 1500,
            'status' => RewardVoucher::AVAILABLE,
            'expires_at' => now()->addDays(30),
        ];
    }
}
