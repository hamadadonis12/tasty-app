<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AdminAccessRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for AdminAccessRequest (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<AdminAccessRequest>
 */
class AdminAccessRequestFactory extends Factory
{
    protected $model = AdminAccessRequest::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'ip_address' => fake()->ipv4(),
            'status' => AdminAccessRequest::UNCONFIRMED,
        ];
    }
}
