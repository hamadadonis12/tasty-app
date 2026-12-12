<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A disagreement about an order, raised by the customer or the restaurant (audit G-123).
 */
class Dispute extends Model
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
            'resolution_amount_minor' => 'integer',
            'resolved_at' => 'datetime',
            'items' => 'array',
            'claimed_minor' => 'integer',
            'auto_decision' => 'array',
            'auto_resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** @return HasMany<DisputeEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(DisputeEvent::class);
    }

    /**
     * The customer's photos (plan S2), oldest first.
     *
     * @return HasMany<DisputePhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(DisputePhoto::class)->orderBy('id');
    }
}
