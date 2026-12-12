<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One consent given or withdrawn, for one purpose (close-out A6). Never
 * changed once written; the latest per person and purpose is `is_current`.
 * See App\Application\Privacy\Consents.
 */
class Consent extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'given' => 'boolean',
            'is_current' => 'boolean',
            'given_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * The people who agree to this purpose now: their current row says yes.
     * Select `user_id` from it to filter another query.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAllowing(Builder $query, string $purpose): Builder
    {
        return $query->where('purpose', $purpose)->where('is_current', true)->where('given', true);
    }
}
