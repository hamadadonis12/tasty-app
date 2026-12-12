<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a POS was sent, and answered, about one order. A sandbox order has no
 * TastyLife order: it lives only here.
 *
 * @property int $id
 * @property int $pos_connection_id
 * @property ?int $order_id
 * @property ?string $sandbox_id
 * @property ?array<string, mixed> $sandbox_payload
 * @property ?string $sandbox_status
 * @property ?string $pos_order_id
 * @property ?string $created_event_id
 * @property ?Carbon $sent_at
 * @property ?Carbon $accepted_at
 * @property ?Carbon $rejected_at
 * @property ?int $prep_minutes
 * @property ?Carbon $estimated_ready_at
 * @property ?string $last_pos_status
 * @property ?Carbon $created_at
 */
class PosOrder extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sandbox_payload' => 'array',
            'sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'rejected_at' => 'datetime',
            'prep_minutes' => 'integer',
            'estimated_ready_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PosConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(PosConnection::class, 'pos_connection_id');
    }
}
