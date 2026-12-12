<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A POS call made with an Idempotency-Key, and its answer, so a retry gets
 * the same answer instead of acting twice.
 *
 * @property int $id
 * @property int $pos_connection_id
 * @property string $key
 * @property string $request_hash
 * @property ?int $response_status
 * @property ?array<string, mixed> $response_body
 * @property ?Carbon $completed_at
 * @property Carbon $created_at
 */
class PosIdempotencyKey extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'response_body' => 'array',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
