<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MarketingCampaign;
use App\Models\MarketingVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MarketingVariant> */
class MarketingVariantFactory extends Factory
{
    protected $model = MarketingVariant::class;

    public function definition(): array
    {
        return [
            'campaign_id' => MarketingCampaign::factory(),
            'code' => 'A',
            'split_percent' => 100,
            'title_en' => 'Hello {first_name}',
            'body_en' => 'Something tasty is waiting.',
            'title_fr' => 'Bonjour {first_name}',
            'body_fr' => 'Quelque chose de bon vous attend.',
        ];
    }
}
