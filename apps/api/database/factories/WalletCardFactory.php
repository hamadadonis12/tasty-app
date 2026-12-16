<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\WalletCard;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for WalletCard: a provider token and what may be shown of the
 * card. Never a card number.
 *
 * @extends Factory<WalletCard>
 */
class WalletCardFactory extends Factory
{
    protected $model = WalletCard::class;

    public function definition(): array
    {
        $token = 'tok_'.Str::random(24);

        return [
            'customer_id' => Customer::factory(),
            'provider' => 'simulated_cards',
            'provider_token' => $token,
            'provider_token_hash' => hash('sha256', $token),
            'brand' => 'visa',
            'last4' => '4242',
            'exp_month' => 12,
            'exp_year' => (int) now()->addYears(2)->format('Y'),
        ];
    }
}
