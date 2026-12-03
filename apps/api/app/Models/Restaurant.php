<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Restaurants\RestaurantStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Restaurant extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $r) => $r->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['status' => RestaurantStatus::class, 'setup_submitted_at' => 'datetime'];
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(RestaurantUser::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'restaurant_users')->withPivot('role');
    }

    public function isOrderable(): bool
    {
        return $this->status === RestaurantStatus::Active;
    }
}
