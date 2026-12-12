<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\StatusIncident;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for StatusIncident (enterprise gaps A8): an open, minor note.
 *
 * @extends Factory<StatusIncident>
 */
class StatusIncidentFactory extends Factory
{
    protected $model = StatusIncident::class;

    public function definition(): array
    {
        return [
            'title_en' => 'Payments delayed',
            'title_fr' => 'Paiements retardés',
            'impact' => 'minor',
            'status' => 'investigating',
            'components' => ['payments'],
        ];
    }
}
