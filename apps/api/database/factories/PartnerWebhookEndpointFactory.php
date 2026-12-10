<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PartnerApp;
use App\Models\PartnerWebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for PartnerWebhookEndpoint (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<PartnerWebhookEndpoint>
 */
class PartnerWebhookEndpointFactory extends Factory
{
    protected $model = PartnerWebhookEndpoint::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'partner_app_id' => PartnerApp::factory(),
            'url' => fake()->word(),
            'event_types' => [],
            'secret' => fake()->word(),
        ];
    }
}
