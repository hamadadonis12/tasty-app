<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedText;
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
        return [
            'lat' => 'float',
            'lng' => 'float',
            'is_default' => 'boolean',
            /*
             * Where the person lives, encrypted (tracker G-71). The commune,
             * neighbourhood and map point stay readable: delivery zones,
             * dispatch and the H3 cell are computed from them in the
             * database (docs/ops/data-protection.md).
             */
            'address' => EncryptedText::class,
            'building' => EncryptedText::class,
            'unit' => EncryptedText::class,
            'floor' => EncryptedText::class,
            'landmark' => EncryptedText::class,
            'instructions' => EncryptedText::class,
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
