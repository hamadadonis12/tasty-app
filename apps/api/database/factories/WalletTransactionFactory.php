<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for WalletTransaction: the header of a movement, without its
 * lines. Real movements go through WalletLedger::post.
 *
 * @extends Factory<WalletTransaction>
 */
class WalletTransactionFactory extends Factory
{
    protected $model = WalletTransaction::class;

    public function definition(): array
    {
        return [
            'type' => WalletTransaction::ADJUSTMENT,
            'idempotency_key' => 'factory-'.Str::uuid(),
            'currency' => 'CDF',
            'amount_centimes' => 100_000,
            'created_at' => now(),
        ];
    }
}
