<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DeliveryZone extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $z) => $z->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function cells(): HasMany
    {
        return $this->hasMany(DeliveryZoneCell::class);
    }

    public function covers(string $h3Cell): bool
    {
        return $this->cells()->where('h3_cell', $h3Cell)->exists();
    }
}
