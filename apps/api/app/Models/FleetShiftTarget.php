<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** How many drivers a fleet wants on the road in one hour of the week. */
class FleetShiftTarget extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'hour' => 'integer',
            'drivers_needed' => 'integer',
        ];
    }
}
