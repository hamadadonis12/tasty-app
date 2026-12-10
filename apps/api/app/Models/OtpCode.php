<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedText;
use App\Domain\Customers\OtpPurpose;
use App\Models\Concerns\HasEncryptedPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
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
    use HasEncryptedPhone;
    use HasFactory;
    use MassPrunable;

    protected $guarded = [];

    protected $hidden = ['code_hash', 'phone_hash'];

    protected function casts(): array
    {
        return [
            'purpose' => OtpPurpose::class,
            'phone' => EncryptedText::class,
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

    /**
     * One day.
     *
     * A code lives five minutes. Its row is kept a day for the lockout and
     * for investigating abuse, then removed - it is a hash of a credential and
     * a phone number, and there is no reason to hold either.
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDay());
    }
}
