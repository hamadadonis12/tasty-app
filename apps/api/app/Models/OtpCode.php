<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Customers\OtpPurpose;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time code.
 *
 * There is no accessor for the plaintext because none is stored. Everything
 * here answers questions *about* a code - is it live, has it locked, how many
 * tries are left - and never what it is.
 */
class OtpCode extends Model
{
    protected $guarded = [];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'purpose' => OtpPurpose::class,
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'locked_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function isLive(): bool
    {
        return $this->consumed_at === null
            && $this->locked_at === null
            && $this->expires_at->isFuture();
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    public function attemptsRemaining(): int
    {
        return max(0, (int) config('otp.max_attempts') - $this->attempts);
    }
}
