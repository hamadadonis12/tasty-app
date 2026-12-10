<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One "delivery" row per completed delivery, and at most one "tip" row
 * (tracker #54), guaranteed by a unique index on (delivery_id, kind).
 */
class DriverEarning extends Model
{
    use HasFactory;

    /** The trip itself, as dispatch priced it. */
    public const DELIVERY = 'delivery';

    /** The customer's tip, all of it the driver's. */
    public const TIP = 'tip';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'amount_centimes' => 'integer',
            'breakdown' => 'array',
            'earned_at' => 'datetime',
        ];
    }

    /** A tip the driver collected in cash at the door: already in their hand. */
    public function collectedInCash(): bool
    {
        $breakdown = $this->getAttribute('breakdown');

        return is_array($breakdown) && ($breakdown['collected_in_cash'] ?? false) === true;
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }
}
