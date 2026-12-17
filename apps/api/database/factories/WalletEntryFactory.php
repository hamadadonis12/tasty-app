<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\WalletAccount;
use App\Models\WalletEntry;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for WalletEntry: one line on its own. It does not balance;
 * real movements go through WalletLedger::post.
 *
 * @extends Factory<WalletEntry>
 */
class WalletEntryFactory extends Factory
{
    protected $model = WalletEntry::class;

    public function definition(): array
    {
        return [
            'wallet_transaction_id' => WalletTransaction::factory(),
            'wallet_account_id' => WalletAccount::factory(),
            'amount_centimes' => 100_000,
            'currency' => 'CDF',
            'balance_after_centimes' => 100_000,
            'created_at' => now(),
        ];
    }
}
