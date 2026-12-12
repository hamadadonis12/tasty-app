<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AdBanner;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for AdBanner (tracker G-177): a carousel banner that opens a
 * screen of the app, so it needs no restaurant. No picture: the database
 * allows that (the console and the API require one for the carousel);
 * tests set what they care about.
 *
 * @extends Factory<AdBanner>
 */
class AdBannerFactory extends Factory
{
    protected $model = AdBanner::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'title' => 'Earn points on every order',
            'placement' => 'home_carousel',
            'target_type' => 'app_link',
            'target_app_path' => '/rewards',
            'starts_at' => now(),
        ];
    }
}
