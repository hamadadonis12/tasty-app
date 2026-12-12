<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\StatusAlert;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for StatusAlert (enterprise gaps A8): a payments alert firing.
 *
 * @extends Factory<StatusAlert>
 */
class StatusAlertFactory extends Factory
{
    protected $model = StatusAlert::class;

    public function definition(): array
    {
        return [
            'fingerprint' => Str::lower(Str::random(16)),
            'alertname' => 'PaymentFailures',
            'component' => 'payments',
            'severity' => 'sev2',
            'state' => 'firing',
        ];
    }
}
