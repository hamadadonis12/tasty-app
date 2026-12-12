<?php

declare(strict_types=1);

namespace App\Models;

use App\Application\Cities\CityDirectory;
use App\Domain\Restaurants\RestaurantStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        static::creating(function (self $r): void {
            $r->public_id ??= (string) Str::uuid();
            // A restaurant belongs to a city - the default one unless told
            // otherwise - and, unless told otherwise, prices in that city's
            // currency (audit G-117, G-40).
            $city = app(CityDirectory::class)->find($r->city_id === null ? null : (int) $r->city_id);
            $r->city_id ??= $city->getKey();
            $r->setAttribute('currency', $r->getAttribute('currency') ?? (string) $city->getAttribute('currency'));
        });
    }

    protected function casts(): array
    {
        return [
            'status' => RestaurantStatus::class,
            'setup_submitted_at' => 'datetime',
            'rating_count' => 'integer',
            'rating_total' => 'integer',
            // The stored sizes of the cover and logo (RestaurantImages).
            'cover_variants' => 'array',
            'logo_variants' => 'array',
        ];
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** @return BelongsToMany<Cuisine, $this> */
    public function cuisines(): BelongsToMany
    {
        return $this->belongsToMany(Cuisine::class, 'restaurant_cuisines')->orderBy('position');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'restaurant_tags')->orderBy('position');
    }

    /** @return HasMany<Branch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /** @return HasMany<RestaurantUser, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(RestaurantUser::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'restaurant_users')->withPivot('role');
    }

    public function isOrderable(): bool
    {
        return $this->status === RestaurantStatus::Active;
    }
}
