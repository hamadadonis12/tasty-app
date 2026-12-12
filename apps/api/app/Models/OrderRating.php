<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A customer's rating of a delivered order: the restaurant, and the driver when there was one (audit G-111).
 */
class OrderRating extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return [
            'restaurant_score' => 'integer',
            'driver_score' => 'integer',
            'moderated_at' => 'datetime',
            'restaurant_tags' => 'array',
            'driver_tags' => 'array',
            'replied_at' => 'datetime',
            'reported_at' => 'datetime',
        ];
    }

    /**
     * Reported by the restaurant and not yet looked at: still published, and
     * nobody has moderated it since the report. "Keep" (publish again)
     * records a moderation, so a kept review leaves the queue while its
     * report stays on record (admin design close-out).
     *
     * @param  Builder<OrderRating>  $query
     * @return Builder<OrderRating>
     */
    public function scopeReportedAndUnhandled(Builder $query): Builder
    {
        return $query->whereNotNull('reported_at')
            ->where('status', 'published')
            ->where(fn (Builder $q) => $q->whereNull('moderated_at')->orWhereColumn('moderated_at', '<', 'reported_at'));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<User, $this> */
    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }
}
