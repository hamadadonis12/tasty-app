<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\StatusIncident;
use App\Models\StatusIncidentUpdate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for StatusIncidentUpdate (enterprise gaps A8).
 *
 * @extends Factory<StatusIncidentUpdate>
 */
class StatusIncidentUpdateFactory extends Factory
{
    protected $model = StatusIncidentUpdate::class;

    public function definition(): array
    {
        return [
            'status_incident_id' => StatusIncident::factory(),
            'status' => 'investigating',
            'body_en' => 'Looking into it.',
            'body_fr' => 'Nous regardons.',
        ];
    }
}
