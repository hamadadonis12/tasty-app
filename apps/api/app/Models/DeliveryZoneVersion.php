<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One saved shape of a delivery zone (enterprise gaps A4): the drawn polygon
 * and the H3 cells worked out from it. See the migration for the statuses.
 *
 * @property int $id
 * @property string $public_id
 * @property int $delivery_zone_id
 * @property int $version
 * @property string $status
 * @property array<string, mixed> $geometry
 * @property int $h3_resolution
 * @property list<string> $cells
 * @property int $cell_count
 * @property ?string $note
 * @property ?int $created_by
 * @property ?int $activated_by
 * @property ?Carbon $activated_at
 * @property ?Carbon $created_at
 */
class DeliveryZoneVersion extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $v): void {
            $v->public_id ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'geometry' => 'array',
            'cells' => 'array',
            'version' => 'integer',
            'h3_resolution' => 'integer',
            'cell_count' => 'integer',
            'activated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DeliveryZone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }
}
