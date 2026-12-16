<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\WalletTransfer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for WalletTransfer: one waiting for its code.
 *
 * @extends Factory<WalletTransfer>
 */
class WalletTransferFactory extends Factory
{
    protected $model = WalletTransfer::class;

    public function definition(): array
    {
        return [
            'sender_customer_id' => Customer::factory(),
            'recipient_customer_id' => Customer::factory(),
            'amount_centimes' => 100_000,
            'currency' => 'CDF',
            'status' => WalletTransfer::AWAITING,
            'expires_at' => now()->addMinutes(10),
        ];
    }
}
