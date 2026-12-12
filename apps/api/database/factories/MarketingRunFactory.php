<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MarketingCampaign;
use App\Models\MarketingRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MarketingRun> */
class MarketingRunFactory extends Factory
{
    protected $model = MarketingRun::class;

    public function definition(): array
    {
        return ['campaign_id' => MarketingCampaign::factory(), 'status' => 'queued'];
    }
}
