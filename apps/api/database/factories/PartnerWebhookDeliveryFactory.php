<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for PartnerWebhookDelivery (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<PartnerWebhookDelivery>
 */
class PartnerWebhookDeliveryFactory extends Factory
{
    protected $model = PartnerWebhookDelivery::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'partner_webhook_endpoint_id' => PartnerWebhookEndpoint::factory(),
            'event_id' => (string) Str::uuid(),
            'event_type' => fake()->word(),
            'payload' => [],
        ];
    }
}
