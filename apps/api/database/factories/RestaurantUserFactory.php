<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for RestaurantUser (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<RestaurantUser>
 */
class RestaurantUserFactory extends Factory
{
    protected $model = RestaurantUser::class;

    public function definition(): array
    {
        return [
            'restaurant_id' => Restaurant::factory(),
            'user_id' => User::factory(),
            'role' => 'owner',
        ];
    }

    /** The owner: covers every branch, manages staff. */
    public function owner(): static
    {
        return $this->state(fn (): array => ['role' => 'owner']);
    }

    /** Kitchen or counter staff; every branch unless branches are attached. */
    public function staff(): static
    {
        return $this->state(fn (): array => ['role' => 'staff']);
    }
}
