<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Customers\OtpPurpose;
use App\Models\OtpCode;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for OtpCode (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<OtpCode>
 */
class OtpCodeFactory extends Factory
{
    protected $model = OtpCode::class;

    public function definition(): array
    {
        return [
            'phone' => '+2438'.fake()->unique()->numerify('########'),
            'purpose' => OtpPurpose::cases()[0],
            'code_hash' => hash('sha256', Str::random(16)),
            'expires_at' => now(),
        ];
    }
}
