<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PlusPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for PlusPlan (TastyLife Plus): a monthly plan with free
 * delivery; tests set what they care about.
 *
 * @extends Factory<PlusPlan>
 */
class PlusPlanFactory extends Factory
{
    protected $model = PlusPlan::class;

    public function definition(): array
    {
        return [
            'code' => 'plan-'.Str::lower(Str::random(8)),
            'name_en' => 'Plus',
            'name_fr' => 'Plus',
            'price_minor' => 1500000,
            'currency' => 'CDF',
            'period_days' => 30,
            'benefits' => ['free_delivery' => ['enabled' => true]],
        ];
    }
}
