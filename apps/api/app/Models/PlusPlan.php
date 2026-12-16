<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A TastyLife Plus plan: its price, how long a period lasts and what it
 * gives (App\Application\Growth\PlusPlans words the benefits).
 *
 * @property int $id
 * @property string $public_id
 * @property string $code
 * @property int $price_minor
 * @property string $currency
 * @property int $period_days
 * @property array<string, mixed> $benefits
 * @property bool $active
 */
class PlusPlan extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'period_days' => 'integer',
            'benefits' => 'array',
            'active' => 'boolean',
            'sort' => 'integer',
        ];
    }
}
