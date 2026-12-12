<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Consent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for a consent record (close-out A6): a customer agreeing to
 * marketing by push from the settings screen.
 *
 * @extends Factory<Consent>
 */
class ConsentFactory extends Factory
{
    protected $model = Consent::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'subject' => 'customer',
            'purpose' => 'marketing_push',
            'version' => '2026-12',
            'given' => true,
            'given_at' => now(),
            'source' => 'settings',
            'is_current' => true,
        ];
    }
}
