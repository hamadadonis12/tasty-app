<?php

declare(strict_types=1);

namespace App\Models;

use App\Application\Cities\CityDirectory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DeliveryZone extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $z): void {
            $z->public_id ??= (string) Str::uuid();
            // A coverage zone belongs to a city (audit G-117).
            $z->city_id ??= app(CityDirectory::class)->defaultId();
        });
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** @return HasMany<DeliveryZoneCell, $this> */
    public function cells(): HasMany
    {
        return $this->hasMany(DeliveryZoneCell::class);
    }

    public function covers(string $h3Cell): bool
    {
        return $this->cells()->where('h3_cell', $h3Cell)->exists();
    }
}
