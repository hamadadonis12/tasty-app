<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A note on the public status page, written by an administrator in English
 * and French (enterprise gaps A8; docs/ops/status-page.md).
 *
 * @property int $id
 * @property string $public_id
 * @property string $title_en
 * @property string $title_fr
 * @property string $impact
 * @property string $status
 * @property list<string> $components
 * @property ?int $created_by
 * @property ?Carbon $resolved_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class StatusIncident extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $i): void {
            $i->public_id ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return ['components' => 'array', 'resolved_at' => 'datetime'];
    }

    /** @return HasMany<StatusIncidentUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(StatusIncidentUpdate::class);
    }
}
