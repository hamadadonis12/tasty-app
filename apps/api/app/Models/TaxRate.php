<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A VAT rate for a country, or for one city in it (audit G-115).
 *
 * @property int $id
 * @property string $public_id
 * @property string $country_code
 * @property ?string $city
 * @property string $label
 * @property int $rate_basis_points
 * @property bool $inclusive
 * @property bool $applies_to_fees
 * @property bool $active
 */
class TaxRate extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $rate) => $rate->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'rate_basis_points' => 'integer',
            'inclusive' => 'boolean',
            'applies_to_fees' => 'boolean',
            'active' => 'boolean',
        ];
    }
}
