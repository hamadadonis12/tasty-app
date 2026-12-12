<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MarketingMessage;
use App\Models\MarketingVariant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MarketingMessage> */
class MarketingMessageFactory extends Factory
{
    protected $model = MarketingMessage::class;

    public function definition(): array
    {
        return [
            'variant_id' => MarketingVariant::factory(),
            'campaign_id' => fn (array $a) => MarketingVariant::query()->whereKey($a['variant_id'])->value('campaign_id'),
            'user_id' => User::factory(),
            'status' => 'sent',
            'sent_at' => now(),
            'created_at' => now(),
        ];
    }
}
