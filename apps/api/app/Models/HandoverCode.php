<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The customer's handover code, stored only as an Argon2id hash.
 *
 * There is no accessor for the plaintext because there is no plaintext to
 * return: it exists once, in the response to the customer-side issue call,
 * and is unrecoverable afterwards. No driver-reachable endpoint reads this
 * row.
 */
class HandoverCode extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'locked_at' => 'datetime',
            'failed_attempts' => 'integer',
        ];
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function attemptsRemaining(): int
    {
        return max(0, (int) config('handover.max_attempts') - $this->failed_attempts);
    }
}
