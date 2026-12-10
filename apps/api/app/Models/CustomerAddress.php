<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Providers\H3Index;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CustomerAddress extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saving(function (self $address): void {
            $address->public_id ??= (string) Str::uuid();

            // Derived server-side, like the branch cell. Delivery-zone
            // eligibility is decided from it, so a client must not supply it.
            if ($address->isDirty(['lat', 'lng']) || $address->h3_cell === null) {
                $address->h3_cell = app(H3Index::class)->latLngToCell(
                    (float) $address->lat,
                    (float) $address->lng,
                    (int) config('dispatch.h3.resolution'),
                );
            }
        });
    }

    protected function casts(): array
    {
        return ['lat' => 'float', 'lng' => 'float', 'is_default' => 'boolean'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
