<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PartnerApiKey;
use App\Models\PartnerApp;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for PartnerApiKey (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<PartnerApiKey>
 */
class PartnerApiKeyFactory extends Factory
{
    protected $model = PartnerApiKey::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'partner_app_id' => PartnerApp::factory(),
            'name' => fake()->words(2, true),
            'prefix' => Str::lower(Str::random(16)),
            'key_hash' => hash('sha256', Str::random(16)),
            'last_four' => Str::lower(Str::random(4)),
        ];
    }
}
