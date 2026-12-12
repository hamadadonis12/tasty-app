<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PosConnection;
use App\Models\PosMenuImport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for PosMenuImport: an empty menu, waiting.
 *
 * @extends Factory<PosMenuImport>
 */
class PosMenuImportFactory extends Factory
{
    protected $model = PosMenuImport::class;

    public function definition(): array
    {
        return [
            'pos_connection_id' => PosConnection::factory(),
            'status' => PosMenuImport::QUEUED,
            'dry_run' => true,
            'payload' => ['categories' => [], 'items' => []],
        ];
    }
}
