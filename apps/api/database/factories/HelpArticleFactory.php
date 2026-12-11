<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\HelpArticle;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for HelpArticle (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<HelpArticle>
 */
class HelpArticleFactory extends Factory
{
    protected $model = HelpArticle::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'slug' => Str::lower(Str::random(24)),
            'category' => fake()->word(),
            'title_en' => fake()->word(),
            'title_fr' => fake()->word(),
            'body_en' => fake()->word(),
            'body_fr' => fake()->word(),
        ];
    }
}
