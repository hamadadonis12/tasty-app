<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One dated message under a status page incident.
 *
 * @property int $id
 * @property int $status_incident_id
 * @property string $status
 * @property string $body_en
 * @property string $body_fr
 * @property ?int $created_by
 * @property ?Carbon $created_at
 */
class StatusIncidentUpdate extends Model
{
    use HasFactory;

    protected $guarded = [];

    /** @return BelongsTo<StatusIncident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(StatusIncident::class, 'status_incident_id');
    }
}
