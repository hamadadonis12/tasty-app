<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\WalletAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for WalletAccount: an empty customer wallet. Money is put in
 * through WalletLedger, never by setting the balance.
 *
 * @extends Factory<WalletAccount>
 */
class WalletAccountFactory extends Factory
{
    protected $model = WalletAccount::class;

    public function definition(): array
    {
        return [
            'kind' => WalletAccount::CUSTOMER,
            'customer_id' => Customer::factory(),
            'currency' => 'CDF',
            'balance_centimes' => 0,
        ];
    }
}
