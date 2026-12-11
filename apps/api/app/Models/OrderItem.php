<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class OrderItem extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        // Set here as well as by the column default, so a freshly created
        // line knows its id without a reload (audit G-131 adjustments).
        static::creating(function (self $item): void {
            if ($item->getAttribute('public_id') === null) {
                $item->setAttribute('public_id', (string) Str::uuid());
            }
        });
    }

    protected function casts(): array
    {
        return [
            'unit_price_centimes' => 'integer',
            'line_total_centimes' => 'integer',
            'quantity' => 'integer',
            // What a combo held when it was ordered (audit G-125).
            'components' => 'array',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<OrderItemModifier, $this> */
    public function modifiers(): HasMany
    {
        return $this->hasMany(OrderItemModifier::class);
    }
}
