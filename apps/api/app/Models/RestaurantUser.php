<?php

declare(strict_types=1);

namespace App\Models;

use App\Application\Realtime\RealtimeAudiences;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A person's membership of a restaurant, and the branches they may touch.
 *
 * An empty branch set means the whole restaurant. That is what an owner has;
 * staff are usually narrowed to the branch they actually work in.
 */
class RestaurantUser extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        // Who may join which realtime channel follows membership at once
        // (review L11).
        $forget = fn (self $membership) => RealtimeAudiences::forget((int) $membership->getAttribute('user_id'));
        self::saved($forget);
        self::deleted($forget);
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<Branch, $this> */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'restaurant_user_branches');
    }

    public function coversEveryBranch(): bool
    {
        return $this->branches()->count() === 0;
    }
}
